<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * @package    mod_coursework
 * @copyright  2017 University of London Computer Centre {@link https://www.cosector.com}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursework\auto_grader;

use mod_coursework\allocation\allocatable;
use mod_coursework\models\coursework;
use mod_coursework\models\feedback;
use mod_coursework\stages\final_agreed;
use mod_coursework\traits\autoagreement_functions;
use stdClass;

/**
 * Class percentage_distance is responsible for calculating and applying the automatically agreed grade if the initial
 * assessor grades are within a certain percentage of one another.
 *
 * @package mod_coursework\auto_grader
 */
class percentage_distance implements auto_grader {
    use autoagreement_functions;

    /**
     * @var coursework
     */
    private $coursework;

    /**
     * @var int
     */
    private $percentage;

    /**
     * @var allocatable
     */
    private $allocatable;

    /**
     * @param coursework $coursework
     * @param allocatable $allocatable
     */
    public function __construct($coursework, $allocatable) {
        $this->coursework = $coursework;
        $this->percentage = (int)$this->coursework->automaticagreementrange;
        $this->allocatable = $allocatable;
    }

    /**
     * This will test whether there is a grade already present, test whether the rules for this class match the
     * state of the initial assessor grades and make an automatic grade if they do.
     *
     */
    public function create_auto_grade_if_rules_match() {

        // bounce out if conditions are not right/
        $allocatable = $this->allocatable;
        if (!$allocatable->has_all_initial_feedbacks($this->get_coursework())) {
            return;
        }
        if ($this->get_coursework()->numberofmarkers == 1) {
            return;
        }

        if (!$this->get_coursework()->uses_numeric_grade()) {
            return;
        }

        // Most advanced grading configurations can be automatically calculated, except Rubric when using same method
        // for final grade.
        $controller = $this->get_coursework()->get_advanced_grading_active_controller();
        if (
            $controller &&
            in_array(mod_coursework_get_gradingform_controller_method(get_class($controller)), [
                'rubric',
                'rubric_ranges',
            ]) &&
                $this->get_coursework()->finalstagegrading == 0
        ) {
            return;
        }

        if (!$this->pre_calculation_checks()) {
            return;
        }

        $grades = $this->grades_as_percentages();
        if ($this->grades_are_close_enough($grades)) {
            if (!$allocatable->has_agreed_feedback($this->get_coursework())) {
                $this->create_final_feedback();
            } else {
                // update only if AgreedGrade has been automatic
                $agreedfeedback = $allocatable->get_agreed_feedback($this->get_coursework());
                if ($agreedfeedback->isautomatic) {
                    $this->update_final_feedback($agreedfeedback);
                }
            }
        }

        // trigger events?
    }

    /**
     * Can we perform the calculation?
     * @return bool
     */
    private function pre_calculation_checks(): bool {
        $controller = $this->get_coursework()->get_advanced_grading_active_controller();
        if ($controller && mod_coursework_get_gradingform_controller_method(get_class($controller)) === 'guide') {
            // If it's a marking guide, we need to make sure the criteria can be averaged, in order for the
            // overall final agreed feedback to be averaged.
            return marking_guide_calculator::pre_calculation_checks(
                $this->allocatable->get_submission($this->get_coursework()),
                $this,
            )['result'];
        }
        return true;
    }

    /**
     * Can we perform the calculation?
     * @param array $grades
     * @param array $definition
     * @return bool
     */
    public function can_perform_calculation(array $grades, array $definition): bool {
        // Convert the marks to percentages.
        $percents = [];
        foreach ($grades as $grade) {
            $percents[] = ($grade / $definition['maxscore']) * 100;
        }
        // Are any of the grades beyond the threshold, e.g. 10%? If so, we don't want to calculate.
        if (!$this->grades_are_close_enough($percents)) {
            return false;
        }
        return true;
    }

    /**
     * @return coursework
     */
    private function get_coursework() {
        return $this->coursework;
    }

    /**
     * Get the automatic grade.
     * @param stdClass|feedback $finalfeedback
     * @return int
     */
    private function automatic_grade(stdClass|feedback $finalfeedback) {
        // Advanced marking.
        $controller = $this->get_coursework()->get_advanced_grading_active_controller();
        if ($controller && mod_coursework_get_gradingform_controller_method(get_class($controller)) === 'guide') {
            return marking_guide_calculator::calculate_and_save_criteria_marks(
                $this->allocatable->get_submission($this->get_coursework()),
                $this,
                $finalfeedback,
            );
        }

        // Normal marking.
        $grades = $this->grades_as_percentages();
        return static::perform_calculation($this->get_coursework(), $grades);
    }

    /**
     * Perform the calculation.
     * @param array $grades
     * @return int
     */
    public static function perform_calculation(coursework $coursework, array $grades) {
        return max($grades);
    }

    /**
     * Are the grades close enough?
     * @param array $grades
     * @return bool
     */
    private function grades_are_close_enough(array $grades) {
        // test if the rules apply
        $maxgrade = max($grades);
        $mingrade = min($grades);

        return ($maxgrade - $mingrade) <= $this->percentage;
    }

    /**
     *
     */
    private function create_final_feedback() {
        $feedback =
            [
                'stageidentifier' => final_agreed::STAGE_FINAL_AGREED_1,
                'submissionid' => $this->allocatable->get_submission($this->get_coursework())->id(),
                'lasteditedbyuser' => 0, // Grade was auto generated - zero here shows no user involved.
                'isfinalgrade' => 1, // This is an "agreed" final grade.
                'isautomatic' => 1,
            ];

        if ($this->coursework->autopopulatefeedbackcomment_enabled()) {
            $feedback['feedbackcomment'] = $this->feedback_comments();
        }

        // Create the feedback first, as advanced grading methods need its id to save their fillings against.
        $feedback = feedback::create($feedback);
        $feedback->update_attribute('grade', $this->automatic_grade($feedback));
    }

    /**
     *
     */
    private function update_final_feedback($feedback) {
        global $DB;

        $updatedfeedback = new stdClass();
        $updatedfeedback->id = $feedback->id;
        $updatedfeedback->grade = $this->automatic_grade($feedback);
        $updatedfeedback->lasteditedbyuser = 0;
        $updatedfeedback->isautomatic = 1;

        if ($this->coursework->autopopulatefeedbackcomment_enabled()) {
            $updatedfeedback->feedbackcomment = $this->feedback_comments();
        }

        $DB->update_record('coursework_feedbacks', $updatedfeedback);
    }

    /**
     * @return array
     */
    private function grades_as_percentages() {
        $initialfeedbacks = $this->allocatable->get_initial_feedbacks($this->get_coursework());
        return array_map(function ($feedback) {
            return ($feedback->get_grade() / $this->get_coursework()->get_max_grade()) * 100;
        },
            $initialfeedbacks);
    }

    /**
     * Set percentage.
     * @param int $percentage
     * @return void
     */
    public function set_percentage(int $percentage) {
        $this->percentage = $percentage;
    }
}
