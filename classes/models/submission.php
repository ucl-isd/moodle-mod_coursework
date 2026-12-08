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

namespace mod_coursework\models;

use AllowDynamicProperties;
use coding_exception;
use context;
use context_module;
use core\exception\moodle_exception;
use core_user\fields;
use dml_exception;
use dml_missing_record_exception;
use dml_multiple_records_exception;
use exception;
use file_storage;
use html_writer;
use mod_coursework\ability;
use mod_coursework\allocation\allocatable;
use mod_coursework\candidateprovider_manager;
use mod_coursework\event\assessable_uploaded;
use mod_coursework\framework\table_base;
use mod_coursework\grade_judge;
use mod_coursework\mailer;
use mod_coursework\submission_files;
use moodle_url;
use renderable;
use stdClass;
use stored_file;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/mod/coursework/lib.php');

/**
 * Student submission to a coursework.
 *
 * @property mixed allocatableid
 * @property mixed allocatabletype
 * @property mixed lastupdatedby
 * @property mixed createdby
 * @property mixed timesubmitted
 * @property mixed lastpublished
 */
#[AllowDynamicProperties]
class submission extends table_base implements renderable {
    /**
     * Possible value for mdl_submission.finalised field.
     * Submission has never been finalised, can be finalised by changing to 1.
     */
    const FINALISED_STATUS_NOT_FINALISED = 0;


    /**
     * Possible value for mdl_submission.finalised field.
     * Submission has been finalised, can be un-finalised by changing to 2.
     */
    const FINALISED_STATUS_FINALISED = 1;

    /**
     * Possible value for mdl_submission.finalised field.
     * Submission has previously been finalised, but then manually unfinalised.
     * This status indicates that it should *not* be automatically re-finalised (e.g. by cron).
     * Instead, it must be manually re-finalised by user action (when it will go back to FINALISED_STATUS_FINALISED).
     */
    const FINALISED_STATUS_MANUALLY_UNFINALISED = 2;

    /**
     * @var string
     */
    public static $tablename = 'coursework_submissions';

    /**
     * @var int
     */
    public $courseworkid;

    /**
     * @var int
     */
    public $userid;

    /**
     * @var int author (in the case of on behalf the person who the submission is being made for) #
     * in the case of a submit on behalf of this is the person with the lowest user id number in the group
     */
    public $authorid;

    /**
     * @var int unix timestamp
     */
    public $timecreated;

    /**
     * Flag to show whether the submission has been marked as ready for grading by the student.
     * Possible value for example self::FINALISED_STATUS_FINALISED.
     * @var int
     */
    public $finalisedstatus;

    /**
     * @var
     */
    public $firstname;

    /**
     * @var
     */
    public $lastname;

    /**
     * @var int courseid
     */
    private $courseid;

    /**
     * Holds a reference to the coursework that this submission is part of. Saves passing the coursework instance around.
     * @var coursework
     */
    protected $coursework;

    /**
     * @var string 8 character MD5 of courseworkid and userid
     */
    public $hash;

    /**
     * @var int Unix timestamp, updated each time the submission is saved
     */
    public $timemodified;

    /**
     * @var array Holds all of the feedback records submitted by the tutors. Not initialised so we know
     * not to do repeated DB queries if we find an empty array as cache.
     */
    public $feedbacks;

    /**
     * @var int|submission_files holds all of the files submitted by the student. Will be the draft item id if
     * we are just getting data back from the form.
     */
    public $submissionfiles = null;

    /**
     * @var array holds the allocations records for this submission, if there are any.
     */
    protected $assessorallocations;

    /**
     * @var string An optional SRS code manually entered by the student at submission time.
     */
    public $manualsrscode;

    /**
     * @var int the id of the file area for the submission form
     */
    public $submissionmanager;

    // Constants representing the state that the submission is in. Exponential to enable bitmasking
    // in future if required.

    /**
     * Nothing there yet
     */
    const NOT_SUBMITTED = 1;
    /**
     * Some files submitted, but not marked as finalised, so they can still be edited
     */
    const SUBMITTED = 2;
    /**
     * Marked by student as finalised. No more files can be added. Must happen before deadline.
     */
    const FINALISED = 4;
    /**
     * Some of the required number of markers have provided feedback
     */
    const PARTIALLY_GRADED = 8;
    /**
     * All of the required number of markers have provided feedback
     */
    const FULLY_GRADED = 16;
    /**
     * The publisher has provided an aggregate final feedback and grade ready for the gradebook.
     * This does not apply if there is only one marker
     */
    const FINAL_GRADED = 32;
    /**
     * The final grades (or only grades if just one marker) have been pushed to the gradebook
     */
    const PUBLISHED = 64;

    /**
     * @var stdClass The allocation record for this moderations (if there is one)
     */
    public $moderatorallocation;

    /**
     * @var feedback
     */
    protected $moderatorfeedback;

    /**
     * Current state of this submission
     * @var int|null
     */
    private ?int $currentstate;

    /**
     * Constructor: takes a DB row from the coursework_submissions table. We don't retrieve it first
     * as we may want to overwrite with submitted data or make a new one.
     *
     * @param null $dbrecord
     * @throws dml_exception
     */
    public function __construct($dbrecord = null) {

        global $USER, $DB;

        parent::__construct($dbrecord);

        if (empty($dbrecord)) {
            // Set defaults ready to save as a new record.
            $this->userid = $USER->id;
            $this->timecreated = time();
        }

        if ($this->persisted() && !$this->firstname && !empty($this->userid)) {
            // Get the real first and last name from the user table. We use fullname($this), which needs it,
            // so we can't lazy-load.
            $user = $DB->get_record('user', ['id' => $this->userid]);
            $allnames = fields::get_name_fields();
            foreach ($allnames as $namefield) {
                $this->$namefield = $user->$namefield;
            }
        }
    }

    /**
     * Get an array of submissions that need to be finalised.
     * @param null $courseworkid
     * @return submission[]
     * @throws coding_exception
     * @throws dml_exception
     */
    public static function not_finalised_past_deadline($courseworkid = null) {
        global $DB;

        // Get all submissions that require finalisation and have a deadline.
        $sql = 'SELECT cs.*, co.deadline
                  FROM {coursework_submissions} cs
            INNER JOIN {coursework} co
                    ON co.id = cs.courseworkid
                 WHERE co.deadline != 0
                   AND cs.finalisedstatus = :notfinalised';

        // We want only never finalised submissions (submission::FINALISED_STATUS_NOT_FINALISED).
        // We do not want finalised (submission::FINALISED_STATUS_FINALISED).
        // Nor do we want manually unfinalised, previously finalised (submission::FINALISED_STATUS_MANUALLY_UNFINALISED).
        $params = ['notfinalised' => self::FINALISED_STATUS_NOT_FINALISED];

        if (isset($courseworkid)) {
            $sql .= ' AND cs.courseworkid = :courseworkid';
            $params['courseworkid'] = $courseworkid;
        }
        $submissions = $DB->get_records_sql($sql, $params);

        foreach ($submissions as &$submission) {
            $deadline = $submission->deadline;
            $submission = static::find($submission);

            if ($submission->get_coursework()->personaldeadlines_enabled()) {
                $deadline = $submission->submission_personaldeadline();
            }

            if ($deadline < time()) {
                // if deadline passed check if extension exists
                if ($submission->has_extension()) {
                    // Check if extension is valid
                    $extension = $submission->submission_extension();
                    if ($extension && $extension->extended_deadline > time()) {
                        // Unset as it doesn't need to be autofinalise yet
                        unset($submissions[$submission->id]);
                    }
                }
            } else {
                // Unset as it doesn't need to be autofinalise yet.
                unset($submissions[$submission->id]);
            }
        }
        return $submissions;
    }

    /**
     * Returns whether or not any teacher has given any feedback for this submission. We don't want
     * to allow changes to submissions be made once feedback has been given.
     *
     * @return bool
     */
    public function has_feedback() {
        return (count($this->feedbacks) > 0);
    }

    /**
     * Gets the file options for file managers and submission save operations from the parent
     * coursework.
     *
     * @return array
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_file_options() {
        return $this->get_coursework()->get_file_options();
    }

    /**
     * Setter for course id.
     *
     * @param $courseid
     */
    public function set_course_id($courseid) {
        $this->courseid = $courseid;
    }

    /**
     * Gets course id from the associated coursework.
     *
     * @return int
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_course_id() {
        return $this->get_coursework()->get_course_id();
    }

    /**
     * Gets the course module id from the parent coursework.
     *
     * @return int
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_course_module_id() {
        return $this->get_coursework()->get_coursemodule_id();
    }

    /**
     * Submits the files for this submission into the events queue so that the plagiarism
     * plugins can pick them up.
     *
     * @param null $type
     * @return void
     * @throws \moodle_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public function submit_plagiarism($type = null) {

        global $CFG, $USER;

        if (empty($CFG->enableplagiarism)) {
            return;
        }

        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $this->get_context_id(),
            'mod_coursework',
            'submission',
            $this->id,
            "id",
            false
        );

        $params = [
            'context' => context_module::instance($this->get_coursework()->get_course_module()->id),
            'courseid' => $this->get_course_id(),
            'objectid' => $this->id,
            'relateduserid' => $this->get_author_id(),
            'userid' => $USER->id,
            'anonymous' => $this->get_coursework()->blindmarking_enabled() ? 1 : 0,
            'other' => [
                'content' => '',
                'pathnamehashes' => array_keys($files),
            ],
        ];
        $event = assessable_uploaded::create($params);
        $event->trigger();
    }

    /**
     * Returns all attached files, fetching them if not already cached.
     *
     * @param bool $reset to force the cache to be ignored.
     * @return submission_files
     */
    public function get_submission_files($reset = false): submission_files {

        if (!$reset && $this->submissionfiles instanceof submission_files) {
            return $this->submissionfiles;
        }

        if (!$this->persisted() || !$this->get_context_id()) {
            return new submission_files([], $this);
        }

        $submissionfiles = $this->get_files();

        if ($submissionfiles) {
            $this->submissionfiles = new submission_files($submissionfiles, $this);

            return $this->submissionfiles;
        }

        return new submission_files([], $this);
    }

    public function get_file_annotations() {
        global $USER;

        $fs = new file_storage();

        $annotatedfiles = [];
        $files = $fs->get_area_files($this->get_context_id(), 'mod_coursework', 'submissionannotations', $this->id);
        foreach ($files as $file) {
            if ($file->get_userid() !== $USER->id) {
                continue;
            }
            $annotatedfiles[$file->get_source()] = $file;
        }

        return $annotatedfiles;
    }

    /**
     * @return stored_file|null
     */
    public function get_first_submitted_file() {
        $files = $this->get_submission_files();
        return $files->get_first_submitted_file();
    }

    /**
     * Gets the context id from the parent coursework
     *
     * @return int
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_context_id() {
        return $this->get_coursework()->get_context()->id;
    }

    /**
     * Chained getter.
     *
     * @return context
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_context() {
        return $this->get_coursework()->get_context();
    }

    /**
     * Gets all attached feedbacks, fetching from DB if not already there.
     *
     * @return feedback[] array of raw db records
     * @throws dml_exception
     */
    public function get_feedbacks() {
        if (!is_array($this->feedbacks)) {
            // Sort here is on ID so that if there's any need to get the first one chronologically, we can use reset().

            $this->feedbacks = feedback::get_cached_objects($this->courseworkid, ['submissionid' => $this->id]);
        }

        return $this->feedbacks;
    }

    /**
     * This will return the feedbacks that have been added, but which are not the final feedback.
     *
     * @return feedback[]
     * @throws dml_exception
     */
    public function get_assessor_feedbacks() {
        if (!$this->persisted()) {
            // No submission - empty placeholder.
            return [];
        }

        // Get all other feedbacks whose stageidentifier is not "final_agreed_1"
        // In case of loops, we would like empty array instead of false.
        $feedbacks = feedback::get_cached_objects(
            $this->courseworkid,
            ['submissionid' => $this->id, 'stageidentifier_index' => 'others']
        );

        // Sort by stage identifier ascending (natural order so assessor_10 follows assessor_9), preserving keys.
        uasort($feedbacks, fn($a, $b) => strnatcmp($a->stageidentifier, $b->stageidentifier));

        return $feedbacks;
    }

    /**
     * Function to retrieve a grade for the specific stage
     * @param $stageidentifier
     * @return bool|feedback
     * @throws dml_exception
     */
    public function get_assessor_feedback_by_stage($stageidentifier) {
        return feedback::get_cached_object(
            $this->courseworkid,
            [
                'submissionid' => $this->id,
                'ismoderation' => 0,
                'isfinalgrade' => 0,
                'stageidentifier' => $stageidentifier,
            ]
        ) ?? false;
    }

    /**
     * Function to retrieve a assessor allocated for the specific stage
     * @param $stageidentifier
     * @return ?allocation
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_assessor_allocation_by_stage($stageidentifier) {
        $allocatable = $this->get_allocatable();
        return allocation::get_cached_object(
            $this->get_coursework()->id,
            [
                'allocatableid' => $allocatable->id(),
                'allocatabletype' => $allocatable->type(),
                'stageidentifier' => $stageidentifier,
            ]
        );
    }

    /**
     * @return array|bool|feedback
     * @throws dml_exception
     */
    public function get_agreed_grade() {
        if (!$this->id) {
            // No submission - empty placeholder.
            return [];
        }

        return feedback::get_cached_object(
            $this->courseworkid,
            [
                'submissionid' => $this->id,
                'ismoderation' => 0,
                'isfinalgrade' => 0,
                'stageidentifier' => 'final_agreed_1',
            ]
        ) ?? false;
    }

    /**
     * This will return the final feedback if the record exists, null if not.
     *
     * @throws exception
     * @return ?feedback
     */
    public function get_final_feedback(): ?feedback {
        if (!$this->persisted()) {
            // No submission yet - empty placeholder.
            return null;
        }

        return feedback::get_cached_object(
            $this->courseworkid,
            ['submissionid' => $this->id, 'stageidentifier' => $this->get_final_stage_identifier()]
        );
    }

    /**
     * @return string
     */
    public function get_final_stage_identifier(): string {
        $coursework = $this->get_coursework();

        // If there's only one marking stage then it's assessor 1
        if (!$coursework->has_multiple_markers()) {
            return 'assessor_1';
        }

        // If there are multiple markers and no sampling then it's always final_agreed_1.
        if ($coursework->has_multiple_markers() && !$coursework->sampling_enabled()) {
            return 'final_agreed_1';
        }

        // If multiple markers, sampling is enabled and the submission allocatable is included in any sample stage
        // then it's final_agreed_1.
        if (
            $coursework->has_multiple_markers()
            &&
            $coursework->sampling_enabled()
        ) {
            $allocatable = $this->get_allocatable();
            $includedinsample = assessment_set_membership::cached_objects_exist(
                $coursework->id,
                ['allocatableid' => $allocatable->id(), 'allocatabletype' => $allocatable->type()]
            );

            // Agreed feedback always takes priority if it exists, e.g. where several markers marked the
            // submission before sampling was enabled, so it was agreed without being in the sample.
            $agreedfeedbackexists = feedback::cached_objects_exist(
                $coursework->id,
                ['submissionid' => $this->id, 'stageidentifier' => 'final_agreed_1']
            );

            // If markers beyond the first stage have already marked this submission (e.g. it was double
            // marked before sampling was enabled), it still needs agreeing even though it is not in the sample.
            $laterstagemarked = !empty(array_diff($this->get_assessor_stage_identifiers(), ['assessor_1']));

            if ($includedinsample || $agreedfeedbackexists || $laterstagemarked) {
                return 'final_agreed_1';
            } else {
                return 'assessor_1';
            }
        }

        debugging('Unable to identify final stage identifier, defaulting to assessor_1', DEBUG_DEVELOPER);
        return 'assessor_1';
    }

    /**
     * Gets the final grade from the final feedback record and returns it.
     *
     * @return int|bool false if there isn't one
     * @throws exception
     */
    public function get_final_grade() {

        $finalfeedback = $this->get_final_feedback();
        if ($finalfeedback) {
            return $finalfeedback->get_grade();
        }

        return false;
    }

    /**
     * @return int|null
     */
    public function get_grade_capped_by_submission_time() {
        $gradebookfeedback = $this->get_final_feedback();

        if ($gradebookfeedback && ($this->ready_to_publish()) || $this->already_published()) {
            return $gradebookfeedback->get_grade();
        }

        return null;
    }

    /**
     * Getter function of the state property.
     * The submission is on one of 6 states, depending on what activity has taken place. this will
     * both set and return the current state. This is good for the renderer so it knows how to
     * display the submission.
     * @param bool $includefilescheck only include if need to distinguish between SUBMITTED and NOT_SUBMITTED (see notes below).
     * @return int
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_state(bool $includefilescheck = false): int {
        // Keep result temporarily as this is called many times for same submission during loading of the grading page.
        if (!isset($this->currentstate)) {
            $this->currentstate = $this->get_state_uncached($includefilescheck);
        }
        return $this->currentstate;
    }

    /**
     * Get the raw state not cached version.
     * Usually use @see self::get_state() instead
     * @return int
     * @throws coding_exception
     * @throws dml_exception
     */
    private function get_state_uncached(bool $includefilescheck): int {
        if ($this->get_coursework() == null) {
            return -1;
        }

        if ($this->is_published()) {
            return self::PUBLISHED;
        }

        // Final grade is done.
        $finalfeedback = $this->get_final_feedback();

        if ($finalfeedback && !$this->draft_feedback_exists()) {
            return self::FINAL_GRADED;
        }

        // All feedbacks in.
        $countassessorfeedbacks = count($this->get_assessor_feedbacks());
        $maxfeedbacksreached = $countassessorfeedbacks >= $this->max_number_of_feedbacks();
        if ($maxfeedbacksreached && !$this->any_editable_feedback_exists() && !$this->editable_final_feedback_exist()) {
            return self::FULLY_GRADED;
        }

        // Submitted with only some of the required grades in place.
        if (
            $this->is_finalised()
            &&
            $countassessorfeedbacks > 0
            &&
            ($countassessorfeedbacks < $this->get_coursework()->numberofmarkers || $this->any_editable_feedback_exists())
        ) {
            return self::PARTIALLY_GRADED;
        }

        // Student has marked this as finalised.
        if ($this->is_finalised()) {
            return self::FINALISED;
        }

        if (empty($this->id)) {
            // Not saved / submitted yet.
            return self::NOT_SUBMITTED;
        } else if (!$includefilescheck || $this->has_files()) {
            // Submitted but not yet graded - we have files or are not bothering to check that the submission has files attached.
            return self::SUBMITTED;
        }
        debugging(
            "Submission ID '$this->id' unexpectedly has submitted state with no files attached."
                . " Form validation in mod_coursework/forms/student_submission_form::add_file_manager_to_form() should have prevented this"
        );
        // We have no files attached to this submission so we can treat it as not submitted allowing user to submit with files.
        return self::NOT_SUBMITTED;
    }

    /**
     * Check in DB - does this submission have any uploaded files?
     * Avoid checking this repeatedly (e.g. from ability class) as it will not be particularly fast.
     * @return bool
     */
    public function has_files(): bool {
        global $DB;
        if (!$this->id) {
            return false;
        }
        return $DB->record_exists_sql(
            "SELECT id FROM {files}
                WHERE component = 'mod_coursework'
                  AND filearea = 'submission' AND contextid = :contextid
                  AND itemid = :submissionid AND filename <> '.'",
            [
                'contextid' => $this->get_coursework()->get_context_id(),
                'submissionid' => $this->id,
            ]
        );
    }

    /**
     * Returns the full name or a blank string if anonymous.
     *
     * @param bool $aslink
     * @return string
     * @throws coding_exception
     * @throws dml_exception
     * @throws moodle_exception
     */
    public function get_allocatable_name($aslink = false) {
        global $USER;

        if (
            !$this->get_coursework()->hide_student_identities()
            || $this->get_coursework()->is_configured_to_have_group_submissions()
            || $USER->id == $this->allocatableid
        ) {
            $fullname = $this->get_allocatable()->name();

            $allowed = has_capability('moodle/user:viewdetails', $this->get_context());
            if ($aslink && $allowed) {
                $linkparams = [
                    'id' => $this->userid,
                    'course' => $this->get_coursework()->get_course_id(),
                ];
                $url = new moodle_url('/user/view.php', $linkparams);
                return html_writer::link($url, $fullname);
            } else {
                return $fullname;
            }
        } else {
            return get_string('hidden', 'mod_coursework');
        }
    }

    /**
     * Checks whether there is a grade in the gradebook for this user.
     *
     * @return bool
     */
    public function is_published() {
        return !empty($this->firstpublished);
    }

    /**
     * Getter for the coursework instance. Memoized.
     *
     * @return coursework
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_coursework() {
        if (empty($this->coursework)) {
            $this->coursework = coursework::get_cached_object_from_id($this->courseworkid);
            if (!$this->coursework) {
                throw new coding_exception('Could not find the coursework for submission id ' . $this->id);
            }
        }

        return $this->coursework;
    }

    /**
     * Prevents tight coupling by returning the marker status from the associated coursework.
     *
     * @return bool
     * @throws coding_exception
     */
    public function has_multiple_markers() {
        return $this->get_coursework()->has_multiple_markers();
    }

    /*
     * As with the author id field this function was created to verify that coursework will work correctly with Turnitin
     * Plagiarism plugin that requires the author of a submission to
     */
    public function get_author_id(): int {
        global $USER;

        // If this is a submission on behalf of the student and it is a group submission we have to make sure
        // the author is the first member of the group

        if ($this->allocatabletype == 'user') {
            return $this->allocatableid;
        }

        if (groups_is_member($this->allocatableid, $USER->id)) {
            return $USER->id;
        }

        if ($this->get_coursework()->plagiarism_enabled()) {
            $groupmember = $this->get_tii_group_member_with_eula($this->allocatableid);
            if (!empty($groupmember)) {
                return $groupmember->id;
            }
        }

        $members = groups_get_members($this->allocatableid, 'u.id', 'id');
        if ($members) {
            return reset($members)->id;
        }

        debugging(
            "Unable to determine author",
            DEBUG_ALL
        );

        return $USER->id;
    }

    /**
     * Returns the first group member of the given group who has accepted turnitin's user agreement
     *
     * @param $groupid
     * @return mixed a fieldset object containing the first matching record
     * @throws dml_exception
     */
    public function get_tii_group_member_with_eula($groupid) {

        global  $DB;

        $sql = "
                SELECT  gm.userid as id
                FROM 	{groups_members} gm,
	                    {turnitintooltwo_users} tu
                WHERE 	tu.userid = gm.userid
                AND  	user_agreement_accepted != 0
                AND 	gm.groupid = ?
                ORDER   BY  gm.userid
                LIMIT   1";

        return $DB->get_record_sql($sql, [$groupid]);
    }

    /**
     * Return human readable language string for the row's status.
     *
     * @return string
     * @throws coding_exception
     */
    public function get_status_text() {

        $statustext = '';

        switch ($this->get_state(true)) {
            case self::NOT_SUBMITTED:
                $statustext = get_string('statusnotsubmitted', 'coursework');
                break;

            case self::SUBMITTED:
                $allowearlyfinalisation = $this->get_coursework()->allowearlyfinalisation;
                $statustext = ($allowearlyfinalisation) ? get_string('statusnotfinalised', 'coursework') : get_string('submitted', 'coursework');

                break;

            case self::FINALISED:
                $statustext = get_string('statussubmittedfinalised', 'coursework');

                break;

            case self::PARTIALLY_GRADED:
                if ($this->any_editable_feedback_exists()) {
                    $statustext = get_string('statusfullymarked', 'coursework') . "<br>";
                    $statustext .= get_string('stilleditable', 'coursework');
                } else {
                    $statustext = get_string('statuspartiallymarked', 'coursework');
                }
                break;

            case self::FULLY_GRADED:
                $statustext = get_string('statusfullymarked', 'coursework');
                break;

            case self::FINAL_GRADED:
                $spanfinalgraded = '<span class="badge bg-warning text-dark">' . get_string('statusfinalmarked', 'coursework') . '</span>';

                $spanfinalgradedsingle = '<span class="badge bg-warning text-dark">' . get_string('statusfinalmarkedsingle', 'coursework') . '</span>';

                $statustext = $this->has_multiple_markers() && $this->sampled_feedback_exists() ? $spanfinalgraded : $spanfinalgradedsingle;
                if ($this->editable_final_feedback_exist()) {
                    $statustext .= "<br>" . get_string('finalmarkstilleditable', 'coursework');
                }
                break;

            case self::PUBLISHED:
                $statustext = '<span class="badge bg-success text-white">' . get_string('statusreleased', 'coursework') . '</span>';
                break;
        }

        return $statustext;
    }

    /**
     * @param int $userid
     * @return bool
     * @throws coding_exception
     */
    public function belongs_to_user(int $userid): bool {
        if ($this->get_coursework()->is_configured_to_have_group_submissions()) {
            $group = $this->get_coursework()->get_coursework_group_from_user_id($userid);
            return $group && $group->id == $this->allocatableid;
        } else {
            return $userid == $this->allocatableid;
        }
    }

    /**
     * @return bool
     */
    public function ready_to_grade() {
        return $this->get_state() >= self::FINALISED;
    }

    /**
     * @return bool
     */
    public function already_published() {
        return $this->get_state() >= self::PUBLISHED;
    }

    /**
     * @return bool
     */
    public function all_initial_graded() {
        return $this->get_state() >= self::FULLY_GRADED;
    }

    /**
     * Is this submission marked as finalised?
     * @return bool
     */
    public function is_finalised(): bool {
        return $this->finalisedstatus == self::FINALISED_STATUS_FINALISED;
    }

    /**
     * @return bool
     */
    public function final_grade_agreed() {
        return $this->get_state() >= self::FINAL_GRADED;
    }

    /**
     * @return allocatable
     */
    public function get_allocatable(): allocatable {
        /**
         * @var table_base $classname
         */
        $classname = "\\mod_coursework\\models\\" . $this->allocatabletype;
        $retval = $classname::get_cached_object_from_id($this->allocatableid);
        if ($retval === false) {
            return new nullallocatable();
        }
        return $retval;
    }

    /**
     * @return user[]
     * @throws \moodle_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public function get_students(): array {
        $coursework = $this->get_coursework();
        $allocatable = $this->get_allocatable();
        if (
            $coursework->is_configured_to_have_group_submissions()
            &&
            $allocatable instanceof group
        ) {
            return $allocatable->get_members($coursework->get_context(), $coursework->get_course_module());
        } else if (
            !$coursework->is_configured_to_have_group_submissions()
            &&
            $allocatable instanceof user
        ) {
            return [$allocatable];
        } else {
            return [];
        }
    }

    /**
     * @return bool
     * @throws \core\exception\coding_exception
     * @throws coding_exception
     */
    public function ready_to_publish() {
        if ($this->get_coursework()->plagiarism_flagging_enabled()) {
            // check if not stopped by plagiarism flag
            $plagiarism = plagiarism_flag::get_cached_object(
                $this->courseworkid,
                ['submissionid' => $this->id]
            );
            if ($plagiarism && !$plagiarism->can_release_grades()) {
                return false;
            }
        }

        // Already published. Nothing has changed.
        if (!empty($this->lastpublished) && $this->timemodified <= $this->lastpublished) {
            return false;
        }

        // If the final agreed feedback was automatically created, and it's a draft, it can't be released yet.
        $finalfeedback = $this->get_final_feedback();
        if ($finalfeedback && empty($finalfeedback->assessorid) && !$finalfeedback->finalised) {
            return false;
        }

        if (!empty($finalfeedback) && $this->final_grade_agreed() && !$this->editable_final_feedback_exist()) {
            return true;
        }

        return false;
    }

    /**
     * @throws \invalid_parameter_exception
     * @throws \moodle_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public function publish() {

        $studentgradestoupdate = $this->get_grades_to_update();
        $judge = new grade_judge($this->get_coursework());

        // Do not publish if the allocatable has disappeared.
        $allocatable = $this->get_allocatable();
        if (empty($allocatable)) {
            return;
        }

        foreach ($studentgradestoupdate as &$grade) {
            $cappedgrade = $judge->get_grade_for_gradebook($this);
            // Not sure why it needs both.
            $grade->grade = $cappedgrade;
            $grade->rawgrade = $cappedgrade;
            $grade->dategraded = $this->get_final_feedback()->timemodified ?? null;
        }

        if (coursework_grade_item_update($this->get_coursework(), $studentgradestoupdate) == GRADE_UPDATE_OK) {
            if (!$this->is_published()) {
                $this->update_attribute('firstpublished', time());
                // If the agreed grade is still in draft and is an auto grade, mark it as finalised now.
                foreach ($this->get_feedbacks() as $feedback) {
                    if ($feedback->is_auto_grade() && !$feedback->finalised) {
                        $feedback->update_attribute('finalised', 1);
                    }
                }
                $this->update_attribute('firstpublished', time());
                // Send feedback released notification only when first published.
                mailer::queue('feedback', $this->get_coursework()->id(), $this->id());
            }
            $this->update_attribute('lastpublished', time());
        }
    }

    /**
     * @return array
     * @throws coding_exception
     */
    private function get_grades_to_update() {
        $students = $this->students_for_gradebook();
        $studentids = array_keys($students);

        // Only updating, not actually creating?
        $grades = grade_get_grades($this->get_course_id(), 'mod', 'coursework', $this->get_coursework()->id, $studentids);
        $grades = $grades->items[0]->grades;
        foreach ($studentids as $userid) {
            if (!array_key_exists($userid, $grades)) {
                $grades[$userid] = new stdClass();
            }
            $grades[$userid]->userid = $userid;
        }

        return $grades;
    }

    /**
     * @return bool|int
     * @throws coding_exception
     */
    public function get_overall_deadline() {
        if (!$this->get_coursework()->has_deadline()) {
            return false;
        }

        // check if submission has personal deadline
        if ($this->get_coursework()->personaldeadlineenabled) {
            $deadline = $this->submission_personaldeadline();
        } else {
            // if not, use coursework default deadline
            $deadline = $this->get_coursework()->get_deadline();
        }

        if ($this->has_extension()) {
            $deadline = $this->extension_deadline();
        }

        return $deadline;
    }

    /**
     * @return bool|int
     * @throws coding_exception
     */
    public function is_late() {
        $deadline = $this->get_overall_deadline();
        $now = time();

        if (empty($deadline)) {
            return false;
        } else if ($now <= $deadline) {
            return false;
        } else {
            return $now - $deadline;
        }
    }

    /**
     * @return bool|int
     * @throws coding_exception
     */
    public function was_late() {
        $deadline = $this->get_overall_deadline();

        if (empty($deadline)) {
            return false;
        } else if ($this->time_submitted() <= $deadline) {
            return false;
        } else {
            return $this->time_submitted() - $deadline;
        }
    }

    /**
     * @param int $filesid
     * @throws coding_exception
     */
    public function save_files($filesid) {

        file_save_draft_area_files(
            $filesid,
            $this->coursework->get_context_id(),
            'mod_coursework',
            'submission',
            $this->id,
            $this->coursework->get_file_options()
        );

        $this->rename_files();
    }

    /**
     * @return stored_file[]
     * @throws coding_exception
     */
    private function get_files() {
        $fs = get_file_storage();

        return $fs->get_area_files(
            $this->get_context_id(),
            'mod_coursework',
            'submission',
            $this->id,
            "id",
            false
        );
    }

    public function rename_files() {
        $coursework = $this->get_coursework();

        // We rename files if flag is set or blind marking is enabled.
        if (empty($coursework->renamefiles) && empty($coursework->blindmarking_enabled())) {
            return;
        }

        $userid = $this->get_author_id();

        if ($coursework->usecandidate && !candidateprovider_manager::instance()->is_provider_available()) {
            throw new moodle_exception('no_candidate_provider_available', 'mod_coursework');
        } else if ($coursework->usecandidate) {
            $filenamestem = candidateprovider_manager::instance()->get_candidate_number($this->get_course_id(), $userid);
        }

        if (empty($filenamestem)) {
            $filenamestem = $coursework->get_username_hash($userid);
        }

        $counter = 1;
        foreach ($this->get_files() as $file) {
            $filename = $filenamestem
                . '_' . $counter++
                . '.' . pathinfo($file->get_filename())['extension'] ?? pathinfo($file->get_source())['extension'];

            if ($filename !== $file->get_filename()) {
                $file->rename($file->get_filepath(), $filename);
            }
        }
    }

    /**
     * @return int
     */
    public function time_submitted() {
        return $this->timesubmitted;
    }

    /**
     * The name sampled_feedback_exists for this seems suboptimal, as it does not check existence of a feedback.
     * Rather, it checks that a sample set exists / is populated for a given allocatable.
     * @return bool
     * @throws \core\exception\coding_exception|dml_exception
     */
    public function sampled_feedback_exists(): bool {
        $allocatable = $this->get_allocatable();
        return assessment_set_membership::membership_count(
            $this->get_coursework()->id(),
            $allocatable->type(),
            $allocatable->id()
        ) > 0;
    }

    /**
     * How many feedbacks do we expect for this submission?
     * @return int
     * @throws \core\exception\coding_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public function max_number_of_feedbacks(): int {
        if ($this->get_coursework()->sampling_enabled()) {
            $allocatable = $this->get_allocatable();
            $expected = assessment_set_membership::membership_count(
                $this->get_coursework()->id(),
                $allocatable->type(),
                $allocatable->id()
            ) + 1;  // We add one as by default 1st stage is always marked.

            // Stages already marked still count, e.g. if the submission was marked by several markers
            // before sampling was enabled, so it is not in the sample.
            return max($expected, count($this->get_assessor_stage_identifiers()));
        } else {
            return $this->get_coursework()->get_max_markers();
        }
    }

    /**
     * Get the assessor stage identifiers (assessor_1, assessor_2, etc.) that have feedback for this submission,
     * including drafts.
     *
     * @return string[]
     */
    private function get_assessor_stage_identifiers(): array {
        $stageidentifiers = array_map(fn($feedback) => $feedback->stageidentifier, $this->get_assessor_feedbacks());
        return array_values(array_filter($stageidentifiers, fn($stage) => str_starts_with($stage, 'assessor_')));
    }

    /**
     * @return array
     * @throws coding_exception
     */
    public function students_for_gradebook(): array {
        if ($this->get_coursework()->is_configured_to_have_group_submissions()) {
            return groups_get_members($this->allocatableid);
        } else {
            $allocatable = $this->get_allocatable();
            if ($allocatable) {
                return [$allocatable->id() => $allocatable];
            }
        }
        return [];
    }

    /**
     *  Function to get samplings for the submission
     * @return array
     * @throws \core\exception\coding_exception
     */

    public function get_submissions_in_sample() {
        $allocatable = $this->get_allocatable();
        return assessment_set_membership::get_cached_objects(
            $this->courseworkid,
            ['allocatableid' => $allocatable->id, 'allocatabletype' => $allocatable->type()]
        );
    }

    /**
     *  Function to get samplings for the submission
     * @param $stageidentifier
     * @return assessment_set_membership
     * @throws \core\exception\coding_exception
     */

    public function get_submissions_in_sample_by_stage($stageidentifier) {
        return assessment_set_membership::get_cached_object(
            $this->courseworkid,
            [
                'allocatableid' => $this->allocatableid,
                'allocatabletype' => $this->allocatabletype,
                'stageidentifier' => $stageidentifier,
            ]
        );
    }

    /**
     * Check if submission has an extension
     *
     * @return bool
     * @throws \core\exception\coding_exception
     */
    public function has_extension() {
        if (!$this->coursework->extensions_enabled()) {
            return false;
        }

        $extension = deadline_extension::get_cached_object(
            $this->courseworkid,
            ['allocatableid' => $this->allocatableid, 'allocatabletype' => $this->allocatabletype]
        );
        return !empty($extension);
    }

    /**
     * Retrieve details of submission's extension
     *
     * @return ?deadline_extension
     * @throws \core\exception\coding_exception
     */
    public function submission_extension() {
        if (!$this->coursework->extensions_enabled()) {
            return false;
        }

        return deadline_extension::get_cached_object(
            $this->courseworkid,
            ['allocatableid' => $this->allocatableid, 'allocatabletype' => $this->allocatabletype]
        );
    }

    /**
     * Retrieve details of submission's personal deadline, if not given, use corsework default
     *
     * @return mixed
     * @throws coding_exception
     */
    public function submission_personaldeadline() {
        $allocatable = $this->get_allocatable();
        $allocatableid = $allocatable->id();
        $allocatabletype = $allocatable->type();
        $personaldeadline = personaldeadline::get_cached_object(
            $this->courseworkid,
            ['allocatableid' => $allocatableid, 'allocatabletype' => $allocatabletype]
        );

        if ($personaldeadline) {
            $personaldeadline = $personaldeadline->personaldeadline;
        } else {
            $personaldeadline = $this->get_coursework()->deadline;
        }

        return $personaldeadline;
    }

    /**
     * Retrieve submission's extended deadline
     * @return mixed
     */
    public function extension_deadline() {
        return $this->submission_extension()->extended_deadline;
    }

    /**
     * Has assessor graded in any of the initial stages?
     */
    public function is_assessor_initial_grader() {
        global $USER;

        $feedbacks = feedback::get_cached_objects(
            $this->courseworkid,
            ['submissionid' => $this->id, 'assessorid' => $USER->id]
        );
        foreach ($feedbacks as $feedback) {
            if ($feedback->stageidentifier != 'final_agreed_1') {
                return true;
            }
        }
        return false;
    }

    /**
     * Tells us whether any initial feedbacks for this submission are editable
     * This is only for double marked courseworks
     *
     */
    public function editable_feedbacks_exist() {

        $editablefeedbacks = [];
        $coursework = $this->get_coursework();
        if ($coursework->numberofmarkers > 1 && $this->is_finalised()) {
            $editablefeedbacks = feedback::get_cached_objects(
                $coursework->id,
                ['submissionid' => $this->id, 'finalised' => '0']
            );
        }

        return (empty($editablefeedbacks)) ? false : $editablefeedbacks;
    }

    /**
     * Tells us whether any final feedback for this submission is editable
     *
     */
    public function editable_final_feedback_exist() {
        if (!isset($this->editable_final_feedback)) {
            $this->editable_final_feedback = false;
            if ($this->is_finalised()) {
                $coursework = $this->get_coursework();
                $finalfeedback = feedback::get_cached_object(
                    $coursework->id,
                    ['submissionid' => $this->id, 'stageidentifier' => 'final_agreed_1']
                );
                if ($finalfeedback && $finalfeedback->finalised == 0 && $finalfeedback->assessorid <> 0) {
                    $this->editable_final_feedback = true;
                }
            }
        }
        return $this->editable_final_feedback;
    }

    /**
     * Tells us whether any of the feedback for this submission are editable
     *
     */
    public function final_draft_feedbacks_exist() {

        global $DB;

        $sql = "
                    SELECT  *
                    FROM 	{coursework} c,
					        {coursework_submissions} cs,
					        {coursework_feedbacks} cf
			         WHERE 	c.id = cs.courseworkid
			         AND	cs.id = cf.submissionid
			         AND	c.numberofmarkers > 1
			         AND 	cs.finalisedstatus = :submissionfinalised
			         AND	cf.stageidentifier NOT LIKE 'final_agreed%'
			         AND	cs.id = :submissionid
";

        $editablefeedbacks = $DB->get_records_sql($sql, ['submissionid' => $this->id, 'submissionfinalised' => self::FINALISED_STATUS_FINALISED]);

        return (empty($editablefeedbacks)) ? false : $editablefeedbacks;
    }

    /*
    * Determines whether the current user is able to add a turnitin grademark to this submission
    */
    public function can_add_tii_grademark() {
        if ($this->get_coursework()->get_max_markers() == 1) {
            return (has_any_capability(['mod/coursework:addinitialgrade', 'mod/coursework:addministergrades'], $this->get_context()) && $this->ready_to_grade());
        } else {
            return (has_any_capability(['mod/coursework:addagreedgrade', 'mod/coursework:addallocatedagreedgrade', 'mod/coursework:addministergrades'], $this->get_context()) && $this->all_initial_graded());
        }
    }

    /**
     * Determines if any editable feedback still exists
     *
     * @return bool
     */
    public function any_editable_feedback_exists() {

        return count($this->get_assessor_feedbacks()) >= $this->max_number_of_feedbacks() && $this->editable_feedbacks_exist();
    }

    /**
     * Function to check if submission has a valid extension
     *
     * @return bool
     * @throws \core\exception\coding_exception
     */
    public function has_valid_extension() {
        $extension = deadline_extension::get_cached_object(
            $this->courseworkid,
            ['allocatableid' => $this->allocatableid, 'allocatabletype' => $this->allocatabletype]
        );
        return $extension && $extension->extended_deadline > time();
    }

    public function can_be_unfinalised() {
        return  ($this->get_state() == self::FINALISED);
    }

    /**
     * check if the feedback by provided assessor exists
     *
     * @param $assessorid
     * @return bool|false|mixed|stdClass
     * @throws dml_exception
     */
    public function has_specific_assessor_feedback($assessorid) {
        global $DB;

        return $DB->record_exists('coursework_feedbacks', [
            'submissionid' => $this->id,
            'assessorid' => $assessorid,
        ]);
    }

    /**
     * Check if the user can see all the feedback on the submission.
     *
     * There might be some other way to do it. But it seems with all the different rules
     * that there are various occasions when we want to allow viewing feedback, not just based on capabilities.
     *
     * So this works by checking if the user can see each individual piece of feedback, instead of relying
     * just on capabilities.
     *
     * @return bool
     */
    public function can_show_all_feedback(): bool {
        global $USER;
        // First can they view the submission?
        $ability = new ability($USER->id, $this->get_coursework());
        if (!$ability->can('show', $this)) {
            return false;
        }

        $feedbacks = $this->get_feedbacks();

        // If there is no feedback, we don't need to see anything.
        if (!$feedbacks) {
            return false;
        }

        $result = true;
        foreach ($feedbacks as $feedback) {
            $result = $result && $feedback->can_show($this->get_coursework(), $this);
        }
        return $result;
    }

    // Caching
    /**
     *
     * @param int $courseworkid
     * @return array
     * @throws dml_exception
     */
    protected static function get_cache_array(int $courseworkid): array {
        global $DB;
        $records = $DB->get_records(static::$tablename, ['courseworkid' => $courseworkid]);
        $result = array_fill_keys(self::get_valid_cache_keys(), []);
        if ($records) {
            foreach ($records as $record) {
                $object = new self($record);
                $result['id'][$record->id] = $object;
                $result['allocatableid'][$record->allocatableid][] = $object;
                $result['finalisedstatus'][$record->finalisedstatus][] = $object;
                $result['allocatableid-allocatabletype'][$record->allocatableid . '-' . $record->allocatabletype][] = $object;
            }
        }
        return $result;
    }

    /**
     * Get the allowed/expected cache keys for this class when @see self::get_cached_object() is called.
     * @return string[]
     */
    protected static function get_valid_cache_keys(): array {
        return [
            'id',
            'allocatableid',
            'finalisedstatus',
            'allocatableid-allocatabletype',
        ];
    }

    /**
     *
     */
    protected function post_save_hook() {
        self::remove_cache($this->courseworkid);
    }

    /**
     *
     */
    protected function after_destroy() {
        self::remove_cache($this->courseworkid);
    }

    /**
     * Get an array of data for all submission files for this coursework, by participantID-participantType.
     * Used from the grading page to get all at once / avoid getting files once for each row.
     * @param coursework $coursework
     * @param int[] $submissionids optional submission IDs if we only want data for specific users.
     * @param bool $withturnitinlinks whether to fetch and include Turnitin links (normally no as they are fetched later with AJAX)
     * @see submission::get_submission_files()
     * @return array Each user may have multiple files (i.e. nested array).
     */
    public static function get_all_submission_files_data(coursework $coursework, array $submissionids = [], bool $withturnitinlinks = false): array {
        global $DB, $CFG;
        if ($withturnitinlinks) {
            require_once("$CFG->libdir/plagiarismlib.php");
        }
        $contextid = $coursework->get_context_id();
        $sqlparams = ['ctxid' => $contextid];
        if (!empty($submissionids)) {
            [$wheresql, $inparams] = $DB->get_in_or_equal($submissionids, SQL_PARAMS_NAMED);
            $sqlparams = array_merge($sqlparams, $inparams);
            $wheresql = "AND cs.id $wheresql";
        } else {
            $wheresql = '';
        }
        $filerecords = $DB->get_recordset_sql(
            "SELECT cs.id as submissionid, cs.allocatableid, cs.allocatabletype, cs.authorid, f.*
                FROM {files} f
                JOIN {coursework_submissions} cs ON cs.id = f.itemid
                WHERE f.contextid = :ctxid
                AND f.component = 'mod_coursework'
                AND f.filearea = 'submission'
                AND f.filename != '.' $wheresql
                ORDER BY cs.id, f.id",
            $sqlparams
        );

        if (!$filerecords->valid()) {
            return [];
        }
        $results = [];
        $fs = get_file_storage();

        // We return a nested array by allocatable ID.
        foreach ($filerecords as $filerecord) {
            $submissionskey = $filerecord->allocatabletype . "-" . $filerecord->allocatableid;
            if (!isset($results[$submissionskey])) {
                $results[$submissionskey] = [];
            }
            $result = (object)[
                'submissionid' => $filerecord->submissionid,
                'allocatableid' => $filerecord->allocatableid,
                'allocatabletype' => $filerecord->allocatabletype,
                'authorid' => $filerecord->authorid,
                'file' => $fs->get_file_instance($filerecord),
                'fileid' => $filerecord->id,
                'filename' => $filerecord->filename,
                'url' => \moodle_url::make_file_url('/pluginfile.php', '/' . implode('/', [
                        $contextid,
                        'mod_coursework',
                        'submission',
                        $filerecord->submissionid,
                        $filerecord->filename,
                    ]))->out(),
            ];
            if ($withturnitinlinks && $coursework->tii_enabled()) {
                // Normally we do not get Turnitin similarity reports here as they are fetched after page load to improve load time.
                $result->tiilinksHTML = self::plagiarism_get_links(
                    $filerecord->authorid,
                    $fs->get_file_instance($filerecord),
                    $coursework
                );
                $result->tiiloadedattr = "true";
                if (!$result->tiilinksHTML) {
                    // TII returned no information.
                    $result->tiilinksHTML = "<small>" . get_string('turnitinnoreport', 'coursework') . "</small>";
                }
            }
            $results[$submissionskey][] = $result;
        }
        $filerecords->close();
        return $results;
    }

    /**
     * Get multiple submission objects from IDs.
     * @param int[] $submissionids
     * @return array submission objects
     * @throws \core\exception\invalid_parameter_exception
     * @throws coding_exception
     * @throws dml_exception
     */
    public static function get_multiple(array $submissionids): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($submissionids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_sql("SELECT * FROM {coursework_submissions} WHERE id $insql", $params);
        $submissions = [];
        foreach ($records as $record) {
            $submissions[$record->id] = self::find($record, false);
        }
        return $submissions;
    }

    /**
     * Call the core plagairism_get_links function to get turnitin links or mock response if behat testing.
     * @param int $userid User ID or, for group submissions, first member of group.
     * @param stored_file $file the submission file we are checking (could be multiple for one submission).
     * @param coursework $coursework
     * @return string
     * @throws \core\exception\coding_exception
     * @throws \moodle_exception
     * @throws dml_exception
     */
    public static function plagiarism_get_links(int $userid, stored_file $file, coursework $coursework): string {
        if (defined('BEHAT_SITE_RUNNING') && get_config('mod_coursework', 'showtiidummylinks')) {
            return "[TURNITIN DUMMY LINKS HTML]";
        }

        return plagiarism_get_links(
            [
                'userid' => $userid,
                'file' => $file,
                'cmid' => $coursework->get_coursemodule_id(),
                'course' => $coursework->get_course(),
                'coursework' => $coursework->id(),
                'modname' => 'coursework',
            ]
        );
    }


    /**
     * Check if the submission should be flagged for plagiarism.
     *
     * @return string|bool
     */
    public function get_flagged_plagiarism_status(): string|bool {
        $flag = plagiarism_flag::get_plagiarism_flag($this);
        if (!$flag || !($flag->status == plagiarism_flag::INVESTIGATION || $flag->status == plagiarism_flag::NOTCLEARED)) {
            return false;
        }
        return get_string('plagiarism_' . $flag->status, 'mod_coursework');
    }

    /**
     * Reloads the data from the DB columns.
     * Also unset current state which we are storing locally but which may be different now.
     * @param bool $complainifnotfound
     * @return $this
     * @throws dml_exception
     */
    public function reload($complainifnotfound = true) {
        $this->currentstate = null;
        return parent::reload($complainifnotfound);
    }

    /**
     * Does draft feedback exist?
     *
     * @return bool
     */
    public function draft_feedback_exists(): bool {
        $feedback = $this->get_final_feedback();
        return $feedback && $feedback->stageidentifier != 'final_agreed_1' && !$feedback->finalised;
    }
}
