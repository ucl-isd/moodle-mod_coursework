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
 * Manager object for the Grading Audit report.
 *
 * @package    mod_coursework
 * @copyright  2026 onwards Catalyst IT {@link http://www.catalyst-eu.net/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Conn Warwicker <conn.warwicker@catalyst-eu.net>
 */

namespace mod_coursework;

use context_module;
use core\context\module;
use mod_coursework\event\moderator_appraisal_created;
use mod_coursework\event\moderator_appraisal_deleted;
use mod_coursework\event\moderator_appraisal_updated;
use mod_coursework\forms\moderator_stats_form;
use mod_coursework\models\coursework;
use mod_coursework\models\submission;
use mod_coursework\stages\assessor;
use mod_coursework\stages\final_agreed;
use mod_coursework\stages\moderator;
use stdClass;

/**
 * Audit class.
 */
class audit {
    /**
     * @var int Course Module ID.
     */
    protected int $cmid;

    /**
     * @var coursework Coursework instance.
     */
    protected coursework $coursework;

    /**
     * @var stdClass Course object.
     */
    protected stdClass $course;

    /**
     * @var moderator_stats_form Form object.
     */
    protected moderator_stats_form $form;

    /**
     * @var stdClass Appraisal record.
     */
    protected stdClass $appraisal;

    /**
     * @var context_module Context object.
     */
    protected context_module $context;

    /**
     * Build the audit object from the course module id.
     * @param int $cmid
     */
    public function __construct(int $cmid) {
        // Get the course and course module if it's a valid coursework cmid.
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'coursework');
        $this->cmid = $cmid;
        $this->course = $course;
        $this->coursework = coursework::get_from_id($cm->instance, MUST_EXIST);
        $this->context = context_module::instance($cmid);
    }

    /**
     * Set the form object.
     * @param moderator_stats_form $form
     * @return void
     */
    public function set_form(moderator_stats_form $form): void {
        $this->form = $form;
    }

    /**
     * Set appraisal record.
     * @param stdClass $data
     */
    public function set_appraisal(stdClass $data): void {
        $this->appraisal = $data;
    }

    /**
     * Get the HTML to print from the template.
     * @return string
     */
    public function report(): string {
        global $OUTPUT;
        // Information about the assessment.
        $assessmentinfo = $this->get_assessment_information_data();

        // Marking summary.
        $markingsummary = $this->get_marking_summary();

        // Stats per marker.
        $markerstats = $this->get_marker_statistics($markingsummary['submissions']);
        $agreedmarkingstats = [];

        if ($this->coursework->moderation_agreement_enabled()) {
            // Moderation data per moderator.
            $moderatorstats = $this->get_moderation_data();

            // Moderation summary.
            $moderationsummary = $this->get_moderation_summary($moderatorstats);

            // Moderation sample.
            $moderationsample = $this->get_moderation_sample($markerstats, $moderatorstats);
        } else {
            $moderatorstats = [];
            $moderationsummary = [];
            $moderationsample = [];
            $agreedmarkingstats = $this->get_marker_statistics($markingsummary['submissions'], true, 'agreed_');
        }

        // Merge all the data into one object for the template.
        $data = (object)array_merge(
            $assessmentinfo,
            $markingsummary,
            $markerstats,
            $moderatorstats,
            $moderationsummary,
            $moderationsample,
            $this->get_boundary_end_marks(),
            $agreedmarkingstats,
        );

        if ($this->coursework->moderation_agreement_enabled()) {
            $data->moderation_agreement_enabled = true;
        }

        if (isset($this->form)) {
            $data->form = $this->form->render();
        } else if (isset($this->appraisal)) {
            $data->appraisal = $this->appraisal;
        }

        return $OUTPUT->render_from_template('mod_coursework/audit/report', $data);
    }

    /**
     * Get the data for the moderation sample section.
     *
     * @param array $markerstats
     * @param array $moderatorstats
     * @return array
     */
    protected function get_moderation_sample(array $markerstats, array $moderatorstats): array {
        $data = ['moderation_sample' => [
            'marked' => [
                'boundaries' => [],
                'total' => 0,
            ],
            'moderated' => [
                'boundaries' => [],
                'total' => 0,
            ],
        ]];

        if (isset($markerstats['marker_stats_data'])) {
            foreach ($markerstats['marker_stats_data'] as $marker) {
                foreach ($marker['boundaries'] as $key => $boundary) {
                    if (!isset($data['moderation_sample']['marked']['boundaries'][$key])) {
                        $data['moderation_sample']['marked']['boundaries'][$key] = 0;
                    }
                    $data['moderation_sample']['marked']['boundaries'][$key] += $boundary;
                    $data['moderation_sample']['marked']['total'] += $boundary;
                }
            }
        }

        if (isset($moderatorstats['moderator_stats'])) {
            foreach ($moderatorstats['moderator_stats'] as $moderator) {
                foreach ($moderator['boundaries'] as $key => $boundary) {
                    if (!isset($data['moderation_sample']['moderated']['boundaries'][$key])) {
                        $data['moderation_sample']['moderated']['boundaries'][$key] = 0;
                    }
                    $data['moderation_sample']['moderated']['boundaries'][$key] += $boundary;
                    $data['moderation_sample']['moderated']['total'] += $boundary;
                }
            }
        }

        return $data;
    }

    /**
     * Get the data for the moderation summary section.
     * @param array $moderatorstats
     * @return array
     */
    protected function get_moderation_summary(array $moderatorstats): array {
        $data = ['moderation_stats' => [
            'total' => 0,
            'total_agreed' => 0,
            'total_disagreed' => 0,
        ]];

        // Loop through each moderator's stats to count up how many have been moderated.
        if (isset($moderatorstats['moderator_stats'])) {
            foreach ($moderatorstats['moderator_stats'] as $moderator) {
                $data['moderation_stats']['total'] += $moderator['total'];
                $data['moderation_stats']['total_agreed'] += $moderator['agreed'];
                $data['moderation_stats']['total_disagreed'] += $moderator['disagreed'];
            }
        }

        return $data;
    }

    /**
     * Get the data for the marking summary section.
     * @return array
     */
    public function get_marking_summary(): array {
        // Get all submissions made on the activity.
        $submissions = submission::find_all(['courseworkid' => $this->coursework->id]);

        // Count the marked submissions by any assessor.
        $marked = $this->count_marked_submissions($submissions, null, true);

        return [
            'submissions' => $submissions,
            'total_submissions' => count($submissions),
            'marked' => $marked,
            'unmarked' => count($submissions) - $marked,
            'summary_stats' => $this->calculate_grade_statistics($this->get_grades(null, true)),
        ];
    }

    /**
     * Get the data we need to display the moderation information.
     * @return array
     */
    protected function get_moderation_data(): array {
        global $DB;

        $data = ['moderator_stats' => []];

        // First, count how many submissions have been moderated.
        $feedbacks = $this->get_feedback();
        if ($feedbacks) {
            $feedbackids = array_keys($feedbacks);
            [$insql, $inparams] = $DB->get_in_or_equal($feedbackids);

            // Get all moderation agreement records for any of these submissions.
            $agreements = $DB->get_records_sql(
                "SELECT a.id, a.moderatorid, a.agreement, f.grade,
                            u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
                       FROM {coursework_mod_agreements} a
                       JOIN {coursework_feedbacks} f ON f.id = a.feedbackid
                       JOIN {coursework_submissions} s ON s.id = f.submissionid
                       JOIN {user} u ON u.id = a.moderatorid
                      WHERE f.id {$insql}",
                $inparams,
            );

            // Loop through the records and split into data per moderator.
            $permoderator = [];
            if ($agreements) {
                foreach ($agreements as $agreement) {
                    if (!isset($permoderator[$agreement->moderatorid])) {
                        $permoderator[$agreement->moderatorid] = [
                            'name' => fullname($agreement),
                            'agreed' => [],
                            'disagreed' => [],
                        ];
                    }
                    $permoderator[$agreement->moderatorid][$agreement->agreement][] = $agreement->grade;
                }
            }

            // Now we've got agree and disagree arrays with every mark they agreed/disagreed with.
            // We need to go through the grade boundaries and work out how many they disagreed with for each.
            $boundaries = $this->get_boundaries();

            foreach ($permoderator as $row) {
                $mdata = [
                    'name' => $row['name'],
                    'boundaries' => [],
                    'agreed' => 0,
                    'disagreed' => 0,
                ];
                foreach ($boundaries as $boundary) {
                    $agreed = $this->count_agreements_within_boundary($row, $boundary, 'agreed');
                    $disagreed = $this->count_agreements_within_boundary($row, $boundary, 'disagreed');

                    // Increase the amount agreed or disagreed by this marker.
                    $mdata['agreed'] += $agreed;
                    $mdata['disagreed'] += $disagreed;

                    // How many were moderated in this boundary?
                    $mdata['boundaries'][] = $agreed + $disagreed;
                }
                $mdata['total'] = $mdata['agreed'] + $mdata['disagreed'];
                $data['moderator_stats'][] = $mdata;
            }
        }
        return $data;
    }

    /**
     * Count agreements of a given type, within a grade boundary.
     * @param array $row Array of data, with 'agreed' and 'disagreed' as keys, and arrays of grades as values.
     * @param array $boundary Min and Max grade for the boundary.
     * @param string $type 'agreed' or 'disagreed'.
     * @return int
     */
    protected function count_agreements_within_boundary(array $row, array $boundary, string $type): int {
        $agreements = $this->adjust_grades_to_percentages($row[$type]);
        // Filter out elements not within the boundaries.
        $min = $boundary[0];
        $max = $boundary[1];
        $filtered = array_filter($agreements, fn($grade) => $grade >= $min && $grade <= $max);
        return count($filtered);
    }

    /**
     * Get the grade boundaries in an array.
     * @return array
     */
    protected function get_boundaries(): array {
        return coursework::get_grade_boundaries();
    }

    /**
     * Get the data we need to display the per assessor information.
     * @param array $submissions Array of submissions
     * @param bool $finalstageonly If true, only get the data for the final stage.
     * @return array
     */
    protected function get_marker_statistics(array $submissions, bool $finalstageonly = false, string $keyprefix = ''): array {
        $boundaries = $this->get_boundaries();

        $data = [
            $keyprefix . 'marker_stats_headers' => [],
            $keyprefix . 'marker_stats_data' => [],
        ];
        foreach ($boundaries as $boundary) {
            $data[$keyprefix . 'marker_stats_headers'][] = $boundary[0] . ' - ' . $boundary[1];
        }

        // Now let's calculate everything per marker.
        $assessors = $this->coursework->get_all_assessors();
        foreach ($assessors as $assessor) {
            // Get the grade data for just this assessor.
            $grades = $this->get_grades($assessor->id, $finalstageonly);

            $assessordata = [];
            $assessordata['name'] = fullname($assessor);

            // Boundary statistics.
            $assessordata['boundaries'] = [];
            foreach ($boundaries as $boundary) {
                $assessordata['boundaries'][] = $this->count_grades_within_boundary($grades, $boundary);
            }

            // Calculate their overall grade statistics.
            $stats = $this->calculate_grade_statistics($grades);
            $assessordata['mean'] = $stats['mean'];
            $assessordata['median'] = $stats['median'];
            $assessordata['sd'] = $stats['sd'];

            // How many of the submissions did this assessor mark?
            $marked = $this->count_marked_submissions($submissions, $assessor->id, $finalstageonly);
            $unmarked = count($submissions) - $marked;

            $assessordata['marked'] = $marked;
            $assessordata['unmarked'] = $unmarked;

            $data[$keyprefix . 'marker_stats_data'][] = $assessordata;
        }

        return $data;
    }

    /**
     * Get all the assessor feedbacks for given assessor at either final stage or marking stage.
     * @param array $submissions
     * @param int|null $assessorid
     * @param bool $finalstage
     * @return array
     */
    protected function get_assessor_feedbacks(array $submissions, ?int $assessorid = null, bool $finalstage = false): array {
        $return = [];
        foreach ($submissions as $submission) {
            // Get all assessor stage feedbacks for this submission.
            if ($finalstage) {
                $identifier = $submission->get_final_stage_identifier();
                $feedback = $submission->get_assessor_feedback_by_stage($identifier);
            } else {
                $feedback = $submission->get_assessor_feedbacks();
            }

            if (!$feedback) {
                continue;
            }

            if (!is_array($feedback)) {
                $feedback = [$feedback];
            }

            // If we specify an assessor, filter by just theirs.
            if (!is_null($assessorid)) {
                $feedback = array_filter($feedback, function ($f) use ($assessorid) {
                    return (int)$f->assessorid === $assessorid;
                });
            }

            // Filter by finalised only.
            $feedback = array_filter($feedback, function ($f) {
                return $f->finalised;
            });

            foreach ($feedback as $f) {
                $return[] = $f;
            }
        }
        return $return;
    }

    /**
     * Count how many of the submissions were marked.
     * @param array $submissions Array of submissions
     * @param int|null $assessorid If this is set, only count those marked by this user.
     * @param bool $finalstageonly If true, only count submissions that have reached the final stage.
     * @return int
     */
    protected function count_marked_submissions(array $submissions, ?int $assessorid = null, bool $finalstageonly = false): int {
        return count($this->get_assessor_feedbacks($submissions, $assessorid, $finalstageonly));
    }

    /**
     * Given a set of grades and an upper/lower boundary, count how many exist within the boundary.
     *
     * @param array $grades Array of grade values.
     * @param array $boundary Boundary array [min, max].
     * @return int
     */
    protected function count_grades_within_boundary(array $grades, array $boundary): int {
        $min = $boundary[0];
        $max = $boundary[1];
        $filtered = array_filter($grades, fn($grade) => $grade >= $min && $grade <= $max);
        return count($filtered);
    }

    /**
     * Adjust grades in the array to percentages, based on maxgrade of the activity.
     * @param array $grades
     * @return array
     */
    protected function adjust_grades_to_percentages(array $grades): array {
        $maxgrade = $this->coursework->get_max_grade();
        if ($maxgrade === 100) {
            return $grades;
        }
        return array_map(fn($grade) => round(($grade / $maxgrade) * 100, 2), $grades);
    }

    /**
     * Get the data we need to display the summary information.
     * @return array
     */
    protected function get_assessment_information_data(): array {
        // Get the assessors assigned on the activity.
        $uniqueassessors = $this->coursework->get_all_assessors();
        $assessors = [];
        foreach ($uniqueassessors as $assessor) {
            $assessors[$assessor->id] = fullname($assessor);
        }

        // Get the moderators for this activity.
        $uniquemoderators = get_users_by_capability(
            \core\context\module::instance($this->cmid),
            'mod/coursework:moderate',
        );
        $moderators = [];
        foreach ($uniquemoderators as $moderator) {
            $moderators[$moderator->id] = fullname($moderator);
        }

        return [
            'course' => $this->course->fullname,
            'coursework' => $this->coursework->name,
            'assessors' => implode(', ', $assessors),
            'moderators' => implode(', ', $moderators),
            'grade_boundaries' => $this->get_boundaries(),
        ];
    }

    /**
     * Calculate grade statistics from supplied grades.
     *
     * @param array $grades Array of grades given
     * @return array
     */
    protected function calculate_grade_statistics(array $grades): array {
        $data = [];

        if (count($grades) < 1) {
            $data['mean'] = 0;
            $data['median'] = 0;
            $data['max'] = 0;
            $data['min'] = 0;
            $data['sd'] = 0;
            $data['flagged'] = $this->count_flagged_submissions();
            return $data;
        }

        // Mean grade.
        $data['mean'] = round((array_sum($grades) / count($grades)), 2);

        // Median grade.
        $midpoint = (int)floor(count($grades) / 2);
        // If there is an odd number of grades, the median will be the exact middle so use that.
        // If there is an even number of grades, average the 2 closest to the middle.
        $data['median'] = round((count($grades) % 2) ? $grades[$midpoint] : ($grades[$midpoint - 1] + $grades[$midpoint]) / 2, 2);

        // Highest grade.
        $data['max'] = max($grades);

        // Lowest grade.
        $data['min'] = min($grades);

        // Standard deviation.
        $data['sd'] = $this->calculate_standard_deviation($grades, (float)$data['mean']);

        // Plagiarism flag count.
        $data['flagged'] = $this->count_flagged_submissions();

        return $data;
    }

    /**
     * Count the number of plagiarism flags on the submissions for this activity.
     * @return int
     */
    protected function count_flagged_submissions(): int {
        global $DB;
        $feedback = $this->get_feedback();
        $ids = array_unique(array_column($feedback, 'submissionid'));
        if ($ids) {
            [$insql, $inparams] = $DB->get_in_or_equal($ids);
            return $DB->count_records_select(
                'coursework_plagiarism_flags',
                "submissionid {$insql}",
                $inparams
            );
        } else {
            return 0;
        }
    }

    /**
     * Calculate the standard deviation of the supplied grades.
     *
     * @param array $values Array of values
     * @param float $mean Mean of the the values
     * @return float
     */
    private function calculate_standard_deviation(array $values, float $mean): float {
        $result = 0;
        foreach ($values as $value) {
            $result += pow(($value - $mean), 2);
        }
        return round(sqrt($result / count($values)), 2);
    }

    /**
     * Get an array of all the unique individual grades given by markers.
     *
     * @param int|null $assessorid Assessor ID (if null, it will get everyone).
     * @param bool $finalstageonly If true, only get grades for the final stage.
     * @return array
     */
    protected function get_grades(?int $assessorid = null, bool $finalstageonly = false): array {
        $submissions = submission::find_all(['courseworkid' => $this->coursework->id]);
        $grades = [];
        $feedbacks = $this->get_assessor_feedbacks($submissions, $assessorid, $finalstageonly);

        // Loop through all the feedback we found.
        foreach ($feedbacks as $feedback) {
            // If there is a grade, add it to the return array.
            if (!is_null($feedback->grade) && $feedback->grade !== '') {
                $grades[] = (float)$feedback->grade;
            }
        }

        sort($grades);

        // If the max grade on the activity is not 100, then we need to adjust the grades into correct percentages.
        $grades = $this->adjust_grades_to_percentages($grades);

        return $grades;
    }

    /**
     * Get all the submitted feedback marks for this activity.
     *
     * @param int|null $assessorid Assessor ID (if null it will get everyone).
     * @return array
     */
    protected function get_feedback(int $assessorid = null): array {
        global $DB;
        $sql = "
            SELECT f.id, f.stageidentifier, f.submissionid, f.grade
              FROM {coursework_feedbacks} f
              JOIN {coursework_submissions} s ON f.submissionid = s.id
             WHERE s.courseworkid = :id
               AND f.finalised = 1
               AND f.stageidentifier LIKE 'assessor_%'
               AND f.ismoderation = 0
        ";
        $params = [
            'id' => $this->coursework->id,
        ];

        if (!is_null($assessorid)) {
            $sql .= " AND f.assessorid = :assessorid";
            $params['assessorid'] = $assessorid;
        }

        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Get appraisal record.
     * @param int $courseworkid
     * @return mixed
     */
    public static function get_moderator_appraisal(int $courseworkid, int $contextid) {
        global $DB;
        $record = $DB->get_record('coursework_moderator_appraisals', ['courseworkid' => $courseworkid]);
        if ($record) {
            $user = $DB->get_record('user', ['id' => $record->modifiedbyuserid]);
            if ($user) {
                $record->user = fullname($user);
            }
            $record->time = userdate($record->modifiedtime);
            $record->representativerecommendations = format_text($record->representativerecommendations, FORMAT_HTML);
            $record->markingcriteriarecommendations = format_text($record->markingcriteriarecommendations, FORMAT_HTML);
            $record->markersmarkingrecommendations = format_text($record->markersmarkingrecommendations, FORMAT_HTML);
            $record->feedbackrecommendations = format_text($record->feedbackrecommendations, FORMAT_HTML);
            $record->goodpracticecomments = format_text($record->goodpracticecomments, FORMAT_HTML);
            $record->generalcomments = format_text($record->generalcomments, FORMAT_HTML);

            foreach (['representative', 'markingcriteriaconsistent', 'markersmarkingconsistent', 'feedbackappropriate'] as $field) {
                $record->{$field . 'label'} = match ((int)$record->{$field}) {
                    1 => get_string('yes'),
                    0 => get_string('no'),
                    -1 => get_string('statusna'),
                };
            }

            // Is there a file upload?
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $contextid,
                'mod_coursework',
                'appraisal',
                $courseworkid,
                'itemid',
                false
            );

            // There can only be 1 file upload.
            $file = reset($files);
            if ($file) {
                $record->url = \moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename(),
                    true,
                );
                $record->filename = $file->get_filename();
            }
        }
        return $record;
    }

    /**
     * Remove appraisal.
     * @param stdClass $appraisal
     * @param module $context
     */
    public function remove_appraisal(stdClass $appraisal, module $context): void {
        global $DB, $USER;

        $DB->delete_records('coursework_moderator_appraisals', [
            'id' => $appraisal->id,
        ]);

        get_file_storage()->delete_area_files(
            $context->id,
            'mod_coursework',
            'appraisal',
            $appraisal->courseworkid
        );

        $event = moderator_appraisal_deleted::create([
            'objectid' => $appraisal->id,
            'userid' => $USER->id ?? 0,
            'context' => $context,
            'other' => [
                'courseworkid' => $appraisal->courseworkid,
            ],
        ]);
        $event->trigger();
    }

    /**
     * Update or insert field/value pair for this appraisal.
     * @param array $data
     * @return bool|int
     */
    protected static function upsert(array $data, module $context, int $courseworkid): bool|int {
        global $DB, $USER;
        $record = new stdClass();
        $record->courseworkid = $courseworkid;
        $record->representative = $data['representative'];
        $record->representativerecommendations = $data['representativerecommendations'];
        $record->markingcriteriaconsistent = $data['markingcriteriaconsistent'];
        $record->markingcriteriarecommendations = $data['markingcriteriarecommendations'];
        $record->markersmarkingconsistent = $data['markersmarkingconsistent'];
        $record->markersmarkingrecommendations = $data['markersmarkingrecommendations'];
        $record->feedbackappropriate = $data['feedbackappropriate'];
        $record->feedbackrecommendations = $data['feedbackrecommendations'];
        $record->goodpracticecomments = $data['goodpracticecomments'];
        $record->generalcomments = $data['generalcomments'];
        $record->modifiedtime = time();
        $record->modifiedbyuserid = $USER->id;
        $record->finalised = $data['finalised'];

        // Does a record exist already?
        $id = $DB->get_field('coursework_moderator_appraisals', 'id', [
            'courseworkid' => $courseworkid,
        ]);

        if ($id) {
            $record->id = $id;
            $updated = $DB->update_record('coursework_moderator_appraisals', $record);
            if ($updated) {
                $event = moderator_appraisal_updated::create([
                    'objectid' => $id,
                    'userid' => $USER->id ?? 0,
                    'context' => $context,
                    'other' => [
                        'courseworkid' => $courseworkid,
                    ],
                ]);
                $event->trigger();
            }
            return $updated;
        } else {
            $newid = $DB->insert_record('coursework_moderator_appraisals', $record);
            $event = moderator_appraisal_created::create([
                'objectid' => $newid,
                'userid' => $USER->id ?? 0,
                'context' => $context,
                'other' => [
                    'courseworkid' => $courseworkid,
                ],
            ]);
            $event->trigger();
            return $newid;
        }
    }

    /**
     * Save the appraisal.
     * @param array $data
     * @param module $context
     * @param int $courseworkid
     */
    public static function save_appraisal(array $data, module $context, int $courseworkid): void {
        // Insert/Update the record.
        static::upsert($data, $context, $courseworkid);

        // Save the file if there is one.
        file_save_draft_area_files(
            $data['file'],
            $context->id,
            'mod_coursework',
            'appraisal',
            $courseworkid,
            [
                'maxfiles' => 1,
                'accepted_types' => ['document'],
            ]
        );
    }

    /**
     * Get all marks on this coursework activity at the end of a boundary.
     * @return array
     */
    public function get_boundary_end_marks(): array {
        global $DB;

        $data = ['boundary_marks' => []];

        $end = [];
        $boundaries = $this->get_boundaries();
        if (!$boundaries) {
            return $data;
        }

        foreach ($boundaries as $boundary) {
            $end[] = $boundary[1];
        }

        $where = [];
        $params = ['courseworkid' => $this->coursework->id];
        $cast = "(CAST(f.grade AS DECIMAL(10,2)) / c.grade) * 100";
        foreach ($end as $key => $val) {
            $where[] = "({$cast} >= :lower{$key} AND {$cast} <= :upper{$key})";
            $params['lower' . $key] = floor($val);
            $params['upper' . $key] = $val;
        }

        $params['stage'] = $this->coursework->get_max_markers() > 1 ? final_agreed::STAGE_FINAL_AGREED_1 : assessor::STAGE_ASSESSOR_1;

        $marks = $DB->get_records_sql(
            "SELECT f.id, {$cast} as grade, s.id as submissionid, s.allocatabletype, s.allocatableid, ma.agreement
               FROM {coursework_feedbacks} f
               JOIN {coursework_submissions} s ON f.submissionid = s.id
               JOIN {coursework} c ON s.courseworkid = c.id
          LEFT JOIN {coursework_mod_agreements} ma ON ma.feedbackid = f.id
              WHERE (" . implode(' OR ', $where) . ")
                AND c.id = :courseworkid
                AND f.finalised = 1
                AND f.stageidentifier = :stage",
            $params
        );

        foreach ($marks as $mark) {
            $obj = [];
            $obj['grade'] = round((float)$mark->grade, 2);
            if ($mark->allocatabletype === 'user') {
                if (!$this->coursework->hide_student_identities()) {
                    $obj['for'] = \mod_coursework\models\user::get_from_id($mark->allocatableid)?->name();
                } else {
                    $obj['for'] = get_string('hidden', 'coursework');
                }
            } else if ($mark->allocatabletype === 'group') {
                $obj['for'] = \mod_coursework\models\group::get_from_id($mark->allocatableid)?->name();
            }
            $obj['agreement'] = $mark->agreement;
            if ($this->coursework->moderation_agreement_enabled() && !$obj['agreement']) {
                $obj['url'] = new \moodle_url(
                    '/mod/coursework/actions/moderations/new.php',
                    [
                        'submissionid' => $mark->submissionid,
                        'feedbackid' => $mark->id,
                        'stageidentifier' => moderator::STAGE_MODERATOR_1,
                    ]
                );
            } else {
                $obj['url'] = new \moodle_url('/mod/coursework/actions/feedbacks/show.php', ['feedbackid' => $mark->id]);
            }
            $data['boundary_marks'][] = $obj;
        }

        return $data;
    }
}
