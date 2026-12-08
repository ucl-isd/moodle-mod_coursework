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
 * Creates an mform for final grade.
 *
 * @package    mod_coursework
 * @copyright  2012 University of London Computer Centre {@link https://www.cosector.com}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursework\forms;

use core\exception\coding_exception;
use core\exception\moodle_exception;
use core\notification;
use form_filemanager;
use gradingform_controller;
use gradingform_instance;
use mod_coursework\ability;
use mod_coursework\models\coursework;
use mod_coursework\models\feedback;
use mod_coursework\models\moderation;
use mod_coursework\models\submission;
use mod_coursework\stages\final_agreed;
use mod_coursework\utils\cs_editor;
use moodleform;
use stdClass;

/**
 * Simple form providing a grade and comment area that will feed straight into the feedback table so
 * that the final comment for the gradebook can be added.
 */
class assessor_feedback_mform extends moodleform {
    /**
     * @var int the id of the submission that the grade pertains to
     */
    public $submissionid;

    /**
     * @var int
     */
    public $assessorid;

    /**
     * @var bool|gradingform_controller|null $gradingcontroller
     */
    private $gradingcontroller;

    /**
     * @var gradingform_instance $gradinginstance
     */
    private $gradinginstance;

    /**
     * @var feedback $feedback
     */
    private feedback $feedback;

    /**
     * @var coursework $coursework
     */
    private coursework $coursework;

    /**
     * @var submission $submission
     */
    private submission $submission;
    /**
     * Makes the form elements.
     */
    public function definition() {
        global $CFG, $OUTPUT, $USER, $PAGE;
        $mform =& $this->_form;

        $this->feedback = $this->_customdata['feedback'];
        $this->coursework = $this->feedback->get_coursework();
        $this->submission = $this->feedback->get_submission();

        $mform->addElement('hidden', 'submissionid', $this->submission->id ?? 0);
        $mform->setType('submissionid', PARAM_INT);

        $mform->addElement('hidden', 'isfinalgrade', $this->feedback->isfinalgrade ?? 0);
        $mform->setType('isfinalgrade', PARAM_INT);

        $mform->addElement('hidden', 'ismoderation', $this->feedback->ismoderation ?? 0);
        $mform->setType('ismoderation', PARAM_INT);

        $mform->addElement('hidden', 'assessorid', $this->feedback->assessorid ?? 0);
        $mform->setType('assessorid', PARAM_INT);

        $mform->addElement('hidden', 'feedbackid', $this->feedback->id ?? 0);
        $mform->setType('feedbackid', PARAM_INT);

        $mform->addElement('hidden', 'stageidentifier', $this->feedback->stageidentifier ?? '');
        $mform->setType('stageidentifier', PARAM_ALPHANUMEXT);

        if ($this->coursework->enablepdfjs()) {
            // The marker's own draft area for PDF annotations, saved with the feedback.
            $mform->addElement('hidden', 'pdfannotations', 0);
            $mform->setType('pdfannotations', PARAM_INT);
        }

        if (feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback)) {
            $this->gradingcontroller = $this->coursework->get_advanced_grading_active_controller();
            $this->gradinginstance = $this->gradingcontroller->get_or_create_instance(
                0,
                $this->feedback->assessorid,
                $this->feedback->id
            );
            $mform->addElement(
                'grading',
                'advancedgrading',
                get_string('mark', 'mod_coursework'),
                ['gradinginstance' => $this->gradinginstance]
            );

            // This link is required by the core behat step to complete a rubric.
            if (defined('BEHAT_SITE_RUNNING')) {
                $mform->addElement('html', '<a href="#">' . get_string('togglezoom', 'mod_assign') . '</a>');
            }
        } else if ($this->coursework->uses_numeric_grade()) {
            // Object to pass to lang string.
            $a = new stdClass();
            $a->min = 0;
            $a->max = $this->coursework->get_max_grade();

            // Custom input type number.
            \MoodleQuickForm::registerElementType(
                'number',
                "$CFG->dirroot/mod/coursework/classes/forms/number_element.php",
                'mod_coursework\forms\number_element'
            );

            $mform->addElement(
                'number',
                'grade',
                get_string('markrange', 'mod_coursework', $a),
                ['required' => 'required',
                'max' => $a->max,
                'min' => 0,
                'step' => 'any']
            );
            $mform->setType('grade', PARAM_LOCALISEDFLOAT);
            $mform->addRule('grade', get_string('err_valueoutofrange', 'mod_coursework'), 'callback', [$this, 'grade_in_range'], 'server');
        } else {
            // We are using a grading scale e.g. competent/not yet competent, so we need a select menu for the grade.
            $mform->addElement(
                'select',
                'grade',
                get_string('mark', 'mod_coursework'),
                make_grades_menu($this->coursework->grade),
                ['id' => 'feedback_grade']
            );
        }

        // Advanced grading total mark. This gets updated by js, so passing 0 vars to template.
        if (feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback)) {
            $options = $this->gradingcontroller->get_options();
            if (in_array(get_class($this->gradingcontroller), ['gradingform_rubric_controller', 'gradingform_rubric_ranges_controller'])) {
                $key = 'showscoreteacher';
            } else {
                $key = null;
            }
            if (is_null($key) || (isset($options[$key]) && $options[$key])) {
                $mform->addElement(
                    'html',
                    $OUTPUT->render_from_template('mod_coursework/marking/totalmark', ['score' => 0, 'maxscore' => 0, 'percent' => 0])
                );
            }
        }

        // Useful to keep the overall comments even if we have a rubric or something. There may be a place
        // in the rubric for comments, but not necessarily an overall comment.
        $mform->addElement('editor', 'feedbackcomment', get_string('feedback', 'mod_coursework'));
        $mform->setType('feedbackcomment', PARAM_RAW);

        $filemanageroptions = [
            'subdirs' => false,
            'accepted_types' => '*',
            'return_types' => FILE_INTERNAL,
        ];

        $uploadfilestring = get_string('uploadafile');
        $this->_form->addElement(
            'filemanager',
            'feedback_manager',
            $uploadfilestring,
            null,
            $filemanageroptions
        );

        // Is this the agreement stage?
        if ($this->feedback->get_stage()->identifier() === final_agreed::STAGE_FINAL_AGREED_1) {
            $this->_form->addElement('editor', 'internalcomment', get_string('internalcomments', 'mod_coursework'));
            $this->_form->setType('internalcomment', PARAM_RAW);
        }

        $moderation = moderation::get_moderator_agreement($this->feedback);
        if ($moderation) {
            $ability = new ability($USER->id, $this->feedback->get_coursework());
            if ($ability->can('show', $moderation)) {
                $objectrenderer = $PAGE->get_renderer('mod_coursework', 'object');
                $mform->addElement('header', 'moderation', get_string('moderationagreement', 'mod_coursework'));
                $mform->addElement(
                    'html',
                    $objectrenderer->render_from_template(
                        'mod_coursework/feedback/viewmoderation',
                        $objectrenderer->get_moderation_model($moderation, $this->feedback)
                    )
                );
            }
        }

        $this->add_submit_buttons($this->feedback->id);
    }

    /**
     * Add submit buttons.
     * @param $feedbackid
     * @throws coding_exception
     */
    public function add_submit_buttons($feedbackid) {
        $buttonarray = [
            $this->_form->createElement('submit', 'submitfeedbackbutton', get_string('saveasdraft', 'coursework')),
            $this->_form->createElement('submit', 'submitbutton', get_string('saveandfinalise', 'coursework')),
        ];

        $this->feedback = $this->_customdata['feedback'];

        $ispublished = $this->feedback->get_submission()->is_published();

        if ($feedbackid &&  !$ispublished) {
            $buttonarray[] = $this->_form->createElement(
                'submit',
                'removefeedbackbutton',
                get_string('removefeedback', 'coursework')
            );
        }
        $buttonarray[] = $this->_form->createElement('cancel', 'cancel', null, ['formnovalidate' => '']);
        $this->_form->addGroup($buttonarray, 'buttonar', '', [' '], false);
        $this->_form->closeHeaderBefore('buttonar');
    }

    /**
     * This is just to grab the data and add it to the feedback object.
     *
     * @return feedback
     * @throws \coding_exception
     * @throws \dml_exception
     */
    public function process_data() {
        $formdata = $this->get_data();

        if (feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback)) {
            $controller = $this->coursework->get_advanced_grading_active_controller();
            $gradinginstance = $controller->get_or_create_instance(0, $this->feedback->assessorid, $this->feedback->id);

            $this->feedback->grade = $gradinginstance->submit_and_get_grade(
                $formdata->advancedgrading,
                $this->feedback->id
            );
        } else {
            $this->feedback->grade = $formdata->grade;
        }

        $this->feedback->feedbackcomment = $formdata->feedbackcomment['text'];
        $this->feedback->feedbackcommentformat = $formdata->feedbackcomment['format'];

        if (isset($formdata->internalcomment)) {
            $this->feedback->internalcomment = $formdata->internalcomment['text'];
            $this->feedback->internalcommentformat = $formdata->internalcomment['format'];
        }

        return $this->feedback;
    }

    /**
     * Saves any of the files that may have been attached. Needs a feedback that has an id.
     *
     * @throws coding_exception
     * @return void
     */
    public function save_feedback_files() {

        if (!$this->feedback->persisted()) {
            throw new coding_exception('Must supply a feedback that has been persisted so we have an itemid to use');
        }

        $formdata = $this->get_data();

        file_save_draft_area_files(
            $formdata->feedback_manager,
            $this->feedback->get_coursework()->get_context()->id,
            'mod_coursework',
            'feedback',
            $this->feedback->id
        );

        if (!empty($formdata->pdfannotations)) {
            \local_pdfjs\local\lib::save_draft(
                $formdata->pdfannotations,
                $this->feedback->get_coursework()->get_context(),
                $this->feedback->id
            );
        }
    }

    /**
     * The draft area holding the marker's PDF annotations, if PDF annotation is enabled.
     *
     * @return int|null
     */
    public function get_annotations_draftitemid(): ?int {
        if (!$this->_form->elementExists('pdfannotations')) {
            return null;
        }

        return (int)$this->_form->getElementValue('pdfannotations') ?: null;
    }

    private function agreeing_final_marking_guide(): bool {
        return
            feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback)
            &&
            $this->coursework->is_using_marking_guide()
            &&
            $this->coursework->has_multiple_markers()
            &&
            $this->feedback->stageidentifier == final_agreed::STAGE_FINAL_AGREED_1;
    }

    /**
     * If there are errors return array of errors ("fieldname" => "error message").
     *
     * Server side rules do not work for uploaded files, implement serverside rules here if needed.
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK (true allowed for backwards compatibility too).
     * @throws \coding_exception
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (
            $this->agreeing_final_marking_guide()
            &&
            $this->coursework->uses_numeric_grade()
            &&
            !$this->gradinginstance->validate_grading_element($data['advancedgrading'])
        ) {
            notification::error(get_string('guidenotcompleted', 'gradingform_guide'));
        } else if (
            !feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback)
            &&
            isset($data['grade'])
            &&
            !$this->grade_in_range($data['grade'])
        ) {
            $errors['grade'] = get_string('err_valueoutofrange', 'coursework');
        }

        // Grade must be set unless using advanced.
        if (
            !feedback::is_stage_using_advanced_grading($this->coursework, $this->feedback) &&
            !isset($data['grade']) &&
            $this->coursework->uses_numeric_grade()
        ) {
            $errors['grade'] = get_string('err_grademissing', 'coursework');
        }

        return $errors;
    }

    /**
     * Validate that the grade is within the allowed range for this coursework.
     *
     * @param mixed $grade The grade value from the form.
     * @return bool
     */
    public function grade_in_range($grade): bool {
        // Convert localized string (like 55,5) to a standard PHP float (55.5).
        $gradeval = unformat_float($grade);

        // If it's not a valid number after unformatting, fail.
        if (!is_numeric($gradeval)) {
            return false;
        }

        $mingrade = 0;
        $maxgrade = (float)$this->coursework->get_max_grade();

        // Check its in range.
        return ($gradeval >= $mingrade && $gradeval <= $maxgrade);
    }

    /**
     * Load in existing data as form defaults.
     * @param stdClass|array $defaultvalues object or array of default values
     */
    public function set_data($defaultvalues) {
        $defaultvalues = (array)$defaultvalues;

        if (isset($defaultvalues['grade'])) {
            // -1 is the magic number to show 50 as "50" and 50.5 as "50.5"
            $defaultvalues['grade'] = format_float($defaultvalues['grade'], -1);
        }

        parent::set_data($defaultvalues);
    }
}
