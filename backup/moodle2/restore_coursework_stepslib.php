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

use mod_coursework\models\allocation;
use mod_coursework\models\submission;
use mod_coursework\models\assessment_set_membership;

class restore_coursework_activity_structure_step extends restore_activity_structure_step {
    /**
     * Define the structure of the restore workflow.
     *
     * @return restore_path_element $structure
     * @throws base_step_exception
     */
    protected function define_structure() {
        $paths = [];

        $paths[] = new restore_path_element('coursework', '/activity/coursework');
        $paths[] = new restore_path_element('coursework_sample_set_rule', '/activity/coursework/coursework_sample_set_rules/coursework_sample_set_rule');

        // To know if we are including userinfo.
        $userinfo = $this->get_setting_value('userinfo');

        if ($userinfo) {
            // Define each element separated.
            // Note: when I started the code I didn't realise that the names were arbitrary
            // and that the coursework_ prefix is not needed.
            // It would be nice to go back and take these out here and in backup.
            // But not essential
            $bits = ['submission' => 'coursework_submissions',
                        'feedback' => 'coursework_submissions/coursework_submission/coursework_feedbacks',
                        'reminder' => 'coursework_reminders',
                        'allocation_pair' => 'coursework_allocation_pairs',
                        'mod_set_rule' => 'coursework_mod_set_rules',
                        'allocation_config' => 'coursework_allocation_configs',
                        'mod_set_member' => 'coursework_mod_set_members',
                        'sample_set_mbr' => 'coursework_sample_set_mbrs',
                        'extension' => 'coursework_extensions',
                        'person_deadline' => 'coursework_person_deadlines',
                        'mod_agreement' => 'coursework_submissions/coursework_submission/coursework_feedbacks/coursework_feedback/coursework_mod_agreements',
                        'plagiarism_flag' => 'coursework_submissions/coursework_submission/coursework_plagiarism_flags'];

            foreach ($bits as $bit => $bitpath) {
                $p = new restore_path_element("coursework_$bit", "/activity/coursework/{$bitpath}/coursework_$bit");
                $paths[] = $p;
            }
        }

        return $this->prepare_activity_structure($paths);
    }

    protected function process_coursework_submission($data) {
        global $DB;
        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $oldid = $data->id;

        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->createdby = $this->get_mappingid('user', $data->createdby);
        $data->lastupdatedby = $this->get_mappingid('user', $data->lastupdatedby);

        // Finalised field was renamed to finalisedstatus.
        if (!isset($data->finalisedstatus) && isset($data->finalised)) {
            $data->finalisedstatus = $data->finalised;
            unset($data->finalised);
        }

        $this->fixallocatable($data);

        $this->updatedate(['timemodified',
                                'timecreated',
                                'timesubmitted',
                                'firstpublished',
                                'lastpublished', ], $data);

        $now = time();
        $this->set_defaults(
            ['timecreated' => $now,
                                  'timemodified' => $now,
                                  'firstpublished' => null,
                                  'lastpublished' => null,
                                  'timesubmitted' => null,
                                  'finalisedstatus' => 0,
                                  'manualsrscode' => ''],
            $data
        );

        if (!$DB->record_exists('coursework_submissions', ['courseworkid' => $data->courseworkid, 'allocatableid' => $data->allocatableid, 'allocatabletype' => $data->allocatabletype])) {
            $newitemid = $DB->insert_record('coursework_submissions', $data);
            $this->set_mapping('coursework_submission', $oldid, $newitemid);

            // Tell system how to map the old submission id to its new one.
            $this->set_mapping('coursework_submission', $oldid, $newitemid, false, null, $this->task->get_old_contextid());
        }
    }

    protected function process_coursework_feedback($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $oldid = $data->id;

        $data->submissionid = $this->get_mappingid('coursework_submission', $data->submissionid);
        $data->assessorid = $this->get_mappingid('user', $data->assessorid);
        $data->lasteditedbyuser = $this->get_mappingid('user', $data->lasteditedbyuser);
        $data->markernumber = $this->get_mappingid('user', $data->markernumber);

        $this->updatedate(['timemodified',
                                'timecreated',
                                'timepublished'], $data);

        $this->check_grade('grade', $data);
        $this->check_grade('cappedgrade', $data);

        $now = time();
        $this->set_defaults(['assessorid' => 0,
                                  'timecreated' => $now,
                                  'timemodified' => $now,
                                  'grade' => '',
                                  'cappedgrade' => '',
                                  'feedbackcomment' => '',
                                  'timepublished' => $now,
                                  'lasteditedbyuser' => 0,
                                  'isfinalgrade' => 0,
                                  'ismoderation' => 0,
                                  'feedbackcommentformat' => FORMAT_HTML,
                                  'markernumber' => 0,
                                  'stageidentifier' => '',
                                  'finalised' => 0,
                                  'isautomatic' => 0,
        ], $data);

        $newitemid = $DB->insert_record('coursework_feedbacks', $data);

        $this->set_mapping('coursework_feedback', $oldid, $newitemid, false, null, $this->task->get_old_contextid());
    }

    protected function process_coursework_reminder($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->userid = $this->get_mappingid('user', $data->userid);

        $this->set_defaults(['remindernumber' => 0], $data);

        $DB->insert_record('coursework_reminder', $data);
    }

    protected function process_coursework_allocation_pair($data) {
        global $DB;
        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->assessorid = $this->get_mappingid('user', $data->assessorid);

        // The "manual" field was renamed to "ismanual" - in theory, old backup may contain old name.
        // In reality, the backup process seems not to be processing pairs anyway.
        // So backups will contain no pair information and this is likely redundant.
        if (isset($data->manual)) {
            $data->ismanual = $data->manual;
            unset($data->manual);
        }

        $this->updatedate(['timelocked'], $data);

        $this->fixallocatable($data);

        $this->set_defaults(
            [
            'assessorid' => 0,
            'ismanual' => 0,
            'moderator' => 0,
            'timelocked' => time(),
            'stageidentifier' => '',
            ],
            $data
        );
        $allocation = allocation::build($data);
        $allocation->save();
    }

    protected function process_coursework_mod_set_rule($data) {
        global $DB;
        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $data->courseworkid = $this->get_new_parentid('coursework');

        $this->set_defaults(['rulename' => '',
                                  'ruleorder' => 0,
                                  'upperlimit' => 0,
                                  'lowerlimit' => 0,
                                  'minimum' => 0], $data);
        $DB->insert_record('coursework_mod_set_members', $data);
    }

    protected function process_coursework_sample_set_rule($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');

        $this->set_defaults(['ruletype' => '',
            'ruleorder' => 0,
            'upperlimit' => 0,
            'lowerlimit' => 0,
            'samplesetpluginid' => 0,
            'stageidentifier' => ''], $data);
        $DB->insert_record('coursework_sample_set_rules', $data);
    }

    protected function process_coursework_allocation_config($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->assessorid = $this->get_mappingid('user', $data->assessorid);

        $this->set_defaults(
            ['allocationstrategy' => '',
                                  'value' => 0,
                                  'purpose' => ''],
            $data
        );

        $DB->insert_record('coursework_allocation_config', $data);
    }

    protected function process_coursework_mod_set_member($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $data->courseworkid = $this->get_new_parentid('coursework');
        $this->fixallocatable($data);
        $this->set_defaults(['stageidentifier' => ''], $data);

        $DB->insert_record('coursework_mod_set_members', $data);
    }

    protected function process_coursework_sample_set_mbr($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');

        $this->fixallocatable($data);

        $this->set_defaults(['allocatableid' => 0,
                                  'allocatabletype' => '',
                                  'stageidentifier' => '',
                                  'selectiontype' => ''], $data);

        assessment_set_membership::create($data);
    }

    protected function process_coursework_extension($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->createdbyid = $this->get_mappingid('user', $data->createdbyid);

        $this->fixallocatable($data);

        $this->updatedate(['extended_deadline'], $data);

        $this->set_defaults(['extended_deadline' => 0,
                                  'pre_defined_reason' => '',
                                  'extrainformationtext' => '',
                                  'extrainformationformat' => FORMAT_HTML], $data);

        $DB->insert_record('coursework_extensions', $data);
    }

    protected function process_coursework_person_deadline($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->courseworkid = $this->get_new_parentid('coursework');
        $data->createdbyid = $this->get_mappingid('user', $data->createdbyid);
        $data->lastmodifiedbyid = $this->get_mappingid('user', $data->lastmodifiedbyid);

        $this->fixallocatable($data);

        $this->updatedate(['personaldeadline',
                                'timecreated',
                                'timemodified'], $data);

        $now = time();
        $this->set_defaults(['personaldeadline' => 0,
                                  'timecreated' => $now,
                                  'timemodified' => 0,
                                  'lastmodifiedbyid' => 0], $data);

        $DB->insert_record('coursework_person_deadlines', $data);
    }

    protected function process_coursework_mod_agreement($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->feedbackid = $this->get_new_parentid('coursework_feedback');
        $data->moderatorid = $this->get_mappingid('user', $data->moderatorid);
        $data->lastmodifiedby = $this->get_mappingid('user', $data->lastmodifiedby);

        $this->fixallocatable($data);

        $this->updatedate(['timecreated',
                                'timemodified'], $data);

        $now = time();
        $this->set_defaults(['timecreated' => $now,
                                  'timemodified' => $now,
                                  'lasteditedby' => 0,
                                  'modcomment' => '',
                                  'modcommentformat' => 1], $data);

        $DB->insert_record('coursework_mod_agreements', $data);
    }

    protected function process_coursework_plagiarism_flag($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);

        $data->submissionid = $this->get_new_parentid('coursework_submission');
        $data->createdby = $this->get_mappingid('user', $data->createdby);
        $data->lastmodifiedby = $this->get_mappingid('user', $data->lastmodifiedby);
        $this->fixallocatable($data);

        $this->updatedate(['timecreated',
                                'timemodified'], $data);

        $now = time();
        $this->set_defaults(['timecreated' => $now,
                                  'timemodified' => $now,
                                  'lastmodifieddby' => 0,
                                  'comment' => '',
                                  'commentformat' => 1], $data);

        $DB->insert_record('coursework_plagiarism_flags', $data);
    }

    /**
     * Process a courswork restore.
     *
     * @param object $data The data in object form
     * @return void
     * @throws base_step_exception
     * @throws dml_exception
     */
    protected function process_coursework($data) {
        global $DB;

        $data = (object)$data;
        $this->fixlegacybackupfields($data);
        $data->course = $this->get_courseid();

        $this->updatedate(['timemodified',
                                'timecreated',
                                'startdate',
                                'generalfeedbacktimepublished',
                                'deadline'], $data);

        $now = time();
        // Taken from install.xml
        $this->set_defaults(['formid' => 0,
                                  'course' => 0,
                                  'name' => '',
                                  'intro' => '',
                                  'introformat' => FORMAT_HTML,
                                  'timecreated' => $now,
                                  'timemodified' => $now,
                                  'grade' => 0,
                                  'deadline' => 0,
                                  'srsinclude' => 0,
                                  'numberofmarkers' => 1,
                                  'blindmarking' => 1,
                                  'maxbytes' => 0,
                                  'generalfeedback' => 0,
                                  'individualfeedback' => 0,
                                  'feedbackcomment' => '',
                                  'feedbackcommentformat' => FORMAT_HTML,
                                  'generalfeedbacktimepublished' => 0,
                                  'courseworktype' => 0,
                                  'assessorallocationstrategy' => 'equal',
                                  'moderationenabled' => 0,
                                  'allocationenabled' => 0,
                                  'viewothersfeedback' => 0,
                                  'autoreleasefeedback' => 0,
                                  'retrospectivemoderation' => 0,
                                  'studentviewcomponentfeedbacks' => 0,
                                  'studentviewmoderatorfeedbacks' => 0,
                                  'strictanonymity' => 0,
                                  'studentviewfinalfeedback' => 1,
                                  'studentviewcomponentgrades' => 1,
                                  'studentviewfinalgrade' => 1,
                                  'studentviewmoderatorgrade' => 0,
                                  'strictanonymitymoderator' => 0,
                                  'allowlatesubmissions' => 0,
                                  'mitigationenabled' => 0,
                                  'enablegeneralfeedback' => 0,
                                  'maxfiles' => 1,
                                  'filetypes' => '',
                                  'usegroups' => 0,
                                  'grouping_id' => 0,
                                  'allowearlyfinalisation' => 0,
                                  'showallfeedbacks' => 0,
                                  'startdate' => 0,
                                  'samplingenabled' => 0,
                                  'extensionsenabled' => 0,
                                  'assessoranonymity' => 0,
                                  'viewinitialgradeenabled' => 0,
                                  'automaticagreement' => 0,
                                  'automaticagreementrange' => 0,
                                  'automaticagreementstrategy' => '',
                                  'averagerounding' => 'mid',
                                  'feedbackreleaseemail' => 0,
                                    'markingdeadlineenabled' => 0,
                                    'initialmarkingdeadline' => 0,
                                    'agreedgrademarkingdeadline' => 0,
                                    'markingreminderenabled' => 0,
                                    'submissionnotification' => '',
                                    'extension' => 0,
                                  'relativeinitialmarkingdeadline' => 0,
                                  'relativeagreedmarkingdeadline' => 0,
                                  'autopopulatefeedbackcomment' => 0,
                                  'moderationagreementenabled' => 0,
                                  'plagiarismflagenabled' => 0], $data);

        $this->check_grade('grade', $data);

        $newitemid = $DB->insert_record('coursework', $data);

        $this->apply_activity_instance($newitemid);
    }

    protected function check_grade($field, &$data) {
        if ($data->$field < 0) {
            // Scale found, get mapping.
            $data->$field = -($this->get_mappingid('scale', abs($data->$field)));
        }
    }

    protected function set_defaults($fields, &$data) {
        foreach ($fields as $name => $default) {
            if (!isset($data->$name)) {
                $data->$name = $default;
            }
        }
    }

    protected function updatedate($fields, &$data) {
        foreach ($fields as $field) {
            $data->$field = $this->apply_date_offset($data->$field);
        }
    }

    /**
     * Point restored PDF annotations at the restored copies of the submission files they annotate.
     *
     * Each annotation records the id of the submission file it annotates as its source, and restored
     * files get new ids. This must run before submission files are renamed, while they still have the
     * names they were backed up with.
     */
    protected function remap_pdf_annotation_sources(): void {
        global $DB;

        $fs = get_file_storage();
        $newcontextid = $this->task->get_contextid();
        $annotations = $fs->get_area_files($newcontextid, 'local_pdfjs', 'pdfannotations', false, 'id', false);
        if (empty($annotations)) {
            return;
        }

        // The backed up submission files, keyed by their old ids.
        $oldfiles = [];
        $records = $DB->get_recordset('backup_files_temp', [
            'backupid' => $this->get_restoreid(),
            'contextid' => $this->task->get_old_contextid(),
            'component' => 'mod_coursework',
            'filearea' => 'submission',
        ]);
        foreach ($records as $record) {
            $oldfile = (object)backup_controller_dbops::decode_backup_temp_info($record->info);
            $oldfiles[$oldfile->id] = $oldfile;
        }
        $records->close();

        foreach ($annotations as $annotation) {
            $oldfile = $oldfiles[$annotation->get_source()] ?? null;
            $newsubmissionid = $oldfile ? $this->get_mappingid('coursework_submission', $oldfile->itemid) : false;
            $newfile = $newsubmissionid ? $fs->get_file(
                $newcontextid,
                'mod_coursework',
                'submission',
                $newsubmissionid,
                $oldfile->filepath,
                $oldfile->filename
            ) : false;

            if ($newfile) {
                $annotation->set_source((string)$newfile->get_id());
            } else {
                // The annotated file was not restored, so nothing can show these annotations.
                $annotation->delete();
            }
        }
    }

    protected function after_execute() {
        global $DB;
        $this->add_related_files('mod_coursework', 'submission', 'coursework_submission');
        $this->add_related_files('mod_coursework', 'feedback', 'coursework_feedback');
        $this->add_related_files('local_pdfjs', 'pdfannotations', 'coursework_feedback');
        $this->remap_pdf_annotation_sources();

        // Fixup names
        $fs = get_file_storage();
        $ctx = context::instance_by_id($this->task->get_contextid());

        $files = $fs->get_area_files($ctx->id, 'mod_coursework', 'submission'); // Array of stored_file

        foreach ($files as $file) {
            if (!$file->is_directory()) {
                $itemid = $file->get_itemid();

                $entry = $DB->get_record(
                    'coursework_submissions',
                    ['id' => $itemid]
                );

                $submission = submission::get_from_id($entry->id);
                $submission->rename_files(); // use cw function to handle file renaming as submission may have few files
            }
        }
    }

    private function fixlegacybackupfields($data): void {
        unset($data->entry_id);

        foreach (
            [
                     'use_groups',
                     'stage_identifier',
                     'coursework_id',
                     'extra_information_text',
                     'extra_information_format',
                     'sample_set_plugin_id',
                     'personal_deadline',
                     'comment_format',
                 ] as $legacyfield
        ) {
            if (isset($data->$legacyfield)) {
                $newfield = str_replace('_', '', $legacyfield);
                $data->$newfield = $data->$legacyfield;
                unset($data->$legacyfield);
            }
        }
    }

    protected function fixallocatable(&$data) {
        if (empty($data->allocatabletype) || empty($data->allocatableid)) {
            return;
        }
        $data->allocatableid = $this->get_mappingid($data->allocatabletype, $data->allocatableid, 0);
    }
}
