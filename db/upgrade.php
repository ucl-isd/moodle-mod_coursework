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
 * This file keeps track of upgrades to the eassessment module
 *
 * Sometimes, changes between versions involve alterations to database
 * structures and other major things that may break installations. The upgrade
 * function in this file will attempt to perform all the necessary actions to
 * upgrade your older installation to the current version. If there's something
 * it cannot do itself, it will tell you what you need to do.  The commands in
 * here will all be database-neutral, using the functions defined in DLL libraries.
 *
 * @package    mod_coursework
 * @copyright  2011 University of London Computer Centre {@link https://www.cosector.com}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;

require_once($CFG->dirroot . '/mod/coursework/lib.php');

/**
 * xmldb_eassessment_upgrade
 *
 * @param int $oldversion
 * @return bool
 * @throws ddl_change_structure_exception
 * @throws ddl_exception
 * @throws ddl_field_missing_exception
 * @throws ddl_table_missing_exception
 */
function xmldb_coursework_upgrade($oldversion) {

    global $DB;

    $dbman = $DB->get_manager(); // Loads ddl manager and xmldb classes.

    if ($oldversion < 2020111602) {
        throw new Exception("Unable to upgrade from versions 2020111602 and earlier");
        // Note this savepoint is 100% unreachable, but needed to pass the upgrade checks.
        upgrade_mod_savepoint(true, 2020111602, 'coursework');
    }

    if ($oldversion < 2024100700) {
        // CTP-3869 rename field manual on table coursework_allocation_pairs to ismanual.
        $table = new xmldb_table('coursework_allocation_pairs');
        $field = new xmldb_field(
            'manual',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            0,
            'assessorid'
        );

        // Launch rename field sourceid.
        $dbman->rename_field($table, $field, 'ismanual');

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2024100700, 'coursework');
    }

    if ($oldversion < 2025082800) {
        // Add usecandidate field to coursework table.
        $table = new xmldb_table('coursework');
        $field = new xmldb_field('usecandidate', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, 0, 'renamefiles');

        // Conditionally launch add field usecandidate.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025082800, 'coursework');
    }

    if ($oldversion < 2025100300) {
        $tablestoaddindex = ['coursework_submissions', 'coursework_extensions', 'coursework_person_deadlines'];
        foreach ($tablestoaddindex as $tablename) {
            // Define index courseworkid-allocatableid-allocatabletype (not unique) to be added to table.
            $table = new xmldb_table($tablename);
            $index = new xmldb_index(
                'courseworkid-allocatableid-allocatabletype',
                XMLDB_INDEX_NOTUNIQUE,
                ['courseworkid', 'allocatableid', 'allocatabletype']
            );

            // Conditionally launch add index courseworkid-allocatableid-allocatabletype.
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }
        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025100300, 'coursework');
    }

    if ($oldversion < 2025100302) {
        $table = new xmldb_table('coursework');
        $upgradefield = new xmldb_field('draftfeedbackenabled');

        if (!$dbman->field_exists($table, $upgradefield)) {
            $dbman->drop_field($table, $upgradefield);
        }

        $upgradefield = new xmldb_field('gradeeditingtime');

        if (!$dbman->field_exists($table, $upgradefield)) {
            $dbman->drop_field($table, $upgradefield);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025100302, 'coursework');
    }

    if ($oldversion < 2025110300) {
        // Rename field finalised on table coursework_submissions to finalisedstatus.
        $table = new xmldb_table('coursework_submissions');
        $field = new xmldb_field('finalised', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timemodified');

        if ($dbman->field_exists($table, $field)) {
            // Launch rename field finalisedstatus.
            $dbman->rename_field($table, $field, 'finalisedstatus');
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025110300, 'coursework');
    }

    if ($oldversion < 2025110600) {
        // Align column names with coding standards.

        $table = new xmldb_table('coursework_feedbacks');
        $field = new xmldb_field('entry_id');

        // Conditionally launch drop field entry_id.
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        // Conditionally rename stage_identifier to stageidentifier for various tables.
        $tables = [
            'coursework_feedbacks',
            'coursework_allocation_pairs',
            'coursework_mod_set_members',
            'coursework_sample_set_rules',
            'coursework_sample_set_mbrs',
        ];
        $field = new xmldb_field('stage_identifier', XMLDB_TYPE_CHAR, 20);
        $newname = 'stageidentifier';
        foreach ($tables as $table) {
            $table = new xmldb_table($table);

            if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
                $dbman->rename_field($table, $field, $newname);
            }
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025110600, 'coursework');
    }

    if ($oldversion < 2025110601) {
        $table = new xmldb_table('coursework');
        $field = new xmldb_field('use_groups', XMLDB_TYPE_INTEGER, 1);
        $newname = 'usegroups';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $table = new xmldb_table('coursework_reminder');
        $field = new xmldb_field('coursework_id', XMLDB_TYPE_INTEGER, 1);
        $newname = 'courseworkid';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $table = new xmldb_table('coursework_extensions');
        $field = new xmldb_field('extra_information_text', XMLDB_TYPE_TEXT);
        $newname = 'extrainformationtext';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $field = new xmldb_field('extra_information_format', XMLDB_TYPE_INTEGER, 2);
        $newname = 'extrainformationformat';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $table = new xmldb_table('coursework_sample_set_rules');
        $field = new xmldb_field('sample_set_plugin_id', XMLDB_TYPE_INTEGER, 10);
        $newname = 'samplesetpluginid';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $table = new xmldb_table('coursework_person_deadlines');
        $field = new xmldb_field('personal_deadline', XMLDB_TYPE_INTEGER, 10);
        $newname = 'personaldeadline';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        $table = new xmldb_table('coursework_plagiarism_flags');
        $field = new xmldb_field('comment_format', XMLDB_TYPE_INTEGER, 2);
        $newname = 'commentformat';

        if ($dbman->field_exists($table, $field) && !$dbman->field_exists($table, $newname)) {
            $dbman->rename_field($table, $field, $newname);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025110601, 'coursework');
    }

    if ($oldversion < 2025120401) {
        // Define key coursework_fk (foreign) to be added to coursework_allocation_pairs.
        $table = new xmldb_table('coursework_allocation_pairs');
        $key = new xmldb_key('coursework_fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key coursework_fk.
        $dbman->add_key($table, $key);

        // Define key assessor_fk (foreign) to be added to coursework_allocation_pairs.
        $table = new xmldb_table('coursework_allocation_pairs');
        $key = new xmldb_key('assessor_fk', XMLDB_KEY_FOREIGN, ['assessorid'], 'user', ['id']);

        // Launch add key assessor_fk.
        $dbman->add_key($table, $key);

        // Define index courseworkid-ix (not unique) to be added to coursework_allocation_pairs.
        $table = new xmldb_table('coursework_allocation_pairs');
        $index = new xmldb_index('courseworkid-ix', XMLDB_INDEX_NOTUNIQUE, ['courseworkid']);

        // Conditionally launch add index courseworkid-ix.
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Define index courseworkid-allocatableid-allocatabletype-ix (not unique) to be added to coursework_allocation_pairs.
        $table = new xmldb_table('coursework_allocation_pairs');
        $index = new xmldb_index('courseworkid-allocatableid-allocatabletype-ix', XMLDB_INDEX_NOTUNIQUE, ['courseworkid', 'allocatableid', 'allocatabletype']);

        // Conditionally launch add index courseworkid-allocatableid-allocatabletype-ix.
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2025120401, 'coursework');
    }

    if ($oldversion < 2026010801) {
        // CTP-5490 performance improvements:
        // Table coursework_extensions - add courseworkid-fk.
        // Table coursework_mod_agreements - add feedbackid-fk, moderatorid-fk.
        // Table coursework_plagiarism_flags - add courseworkid-fk, submissionid-fk.
        // Table coursework_reminder - add courseworkid-fk, userid-fk.
        // Table coursework_sample_set_rules - add courseworkid-fk.
        // Table coursework_sample_set_mbrs - add courseworkid-fk, allocatableid-ix.

        // TABLE coursework_extensions.
        // Define key courseworkid-fk (foreign) to be added to coursework_extensions.
        $table = new xmldb_table('coursework_extensions');
        $key = new xmldb_key('courseworkid-fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key courseworkid-fk.
        $dbman->add_key($table, $key);

        // TABLE coursework_mod_agreements.
        // Define key feedbackid-fk (foreign) to be added to coursework_mod_agreements.
        $table = new xmldb_table('coursework_mod_agreements');
        $key = new xmldb_key('feedbackid-fk', XMLDB_KEY_FOREIGN, ['feedbackid'], 'coursework_feedbacks', ['id']);

        // Launch add key feedbackid-fk.
        $dbman->add_key($table, $key);

        // Define key moderatorid-fk (foreign) to be added to coursework_mod_agreements.
        $table = new xmldb_table('coursework_mod_agreements');
        $key = new xmldb_key('moderatorid-fk', XMLDB_KEY_FOREIGN, ['moderatorid'], 'user', ['id']);

        // Launch add key moderatorid-fk.
        $dbman->add_key($table, $key);

        // TABLE coursework_plagiarism_flags.
        // Define key courseworkid-fk (foreign) to be added to coursework_plagiarism_flags.
        $table = new xmldb_table('coursework_plagiarism_flags');
        $key = new xmldb_key('courseworkid-fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key courseworkid-fk.
        $dbman->add_key($table, $key);

        // Define key submissionid-fk (foreign) to be added to coursework_plagiarism_flags.
        $table = new xmldb_table('coursework_plagiarism_flags');
        $key = new xmldb_key('submissionid-fk', XMLDB_KEY_FOREIGN, ['submissionid'], 'coursework_submissions', ['id']);

        // Launch add key submissionid-fk.
        $dbman->add_key($table, $key);

        // TABLE coursework_reminder.
        // Define key courseworkid-fk (foreign) to be added to coursework_reminder.
        $table = new xmldb_table('coursework_reminder');
        $key = new xmldb_key('courseworkid-fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key courseworkid-fk.
        $dbman->add_key($table, $key);

        // Define key userid-fk (foreign) to be added to coursework_reminder.
        $table = new xmldb_table('coursework_reminder');
        $key = new xmldb_key('userid-fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);

        // Launch add key userid-fk.
        $dbman->add_key($table, $key);

        // TABLE coursework_sample_set_rules.
        // Define key courseworkid-fk (foreign) to be added to coursework_sample_set_rules.
        $table = new xmldb_table('coursework_sample_set_rules');
        $key = new xmldb_key('courseworkid-fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key courseworkid-fk.
        $dbman->add_key($table, $key);

        // TABLE coursework_sample_set_mbrs.
        // Define key courseworkid-fk (foreign) to be added to coursework_sample_set_mbrs.
        $table = new xmldb_table('coursework_sample_set_mbrs');
        $key = new xmldb_key('courseworkid-fk', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);

        // Launch add key courseworkid-fk.
        $dbman->add_key($table, $key);

        // Define index allocatableid-ix (not unique) to be added to coursework_sample_set_mbrs.
        $table = new xmldb_table('coursework_sample_set_mbrs');
        $index = new xmldb_index('allocatableid-ix', XMLDB_INDEX_NOTUNIQUE, ['allocatableid']);

        // Conditionally launch add index allocatableid-ix.
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026010801, 'coursework');
    }

    if ($oldversion < 2026031200) {
        // Define field allowenterguidegradesaspercent to be added to coursework.
        $table = new xmldb_table('coursework');
        $field = new xmldb_field('allowenterguidegradesaspercent', XMLDB_TYPE_INTEGER, 1, null, XMLDB_NOTNULL, null, '0', 'plagiarismflagenabled');

        // Conditionally launch add field allowenterguidegradesaspercent.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026031200, 'coursework');
    }

    if ($oldversion < 2026060400) {
        $table = new xmldb_table('coursework');
        $field = new xmldb_field('moderatorallocationstrategy');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026060400, 'coursework');
    }

    if ($oldversion < 2026070600) {
        // Get grade items for Courseworks whose grade type is Scale.
        $params = [
            'itemtype' => 'mod',
            'itemmodule' => 'coursework',
            'gradetype' => 2, // Equal to GRADE_TYPE_SCALE.
        ];
        // Convert selected Scale grade_items and coursework activities to use points.
        if ($gradeitems = $DB->get_records('grade_items', $params)) {
            $DB->set_field('grade_items', 'gradetype', 1, $params); // Equal to GRADE_TYPE_VALUE.
            foreach ($gradeitems as $gradeitem) {
                $DB->set_field('coursework', 'grade', $gradeitem->grademax, ['id' => $gradeitem->iteminstance]);
            }
        }
        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026070600, 'coursework');
    }

    if ($oldversion < 2026082701) {
        // Define table coursework_moderator_appraisals to be created.
        $table = new xmldb_table('coursework_moderator_appraisals');

        // Adding fields to table coursework_moderator_appraisals.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseworkid', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('representative', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, null);
        $table->add_field('markingcriteriaconsistent', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, null);
        $table->add_field('markingcriteriarecommendations', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('markersmarkingconsistent', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, null);
        $table->add_field('markersmarkingrecommendations', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('feedbackappropriate', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, null);
        $table->add_field('feedbackrecommendations', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('goodpracticecomments', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('generalcomments', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('finalised', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('modifiedtime', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('modifiedbyuserid', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, null);

        // Adding keys to table coursework_moderator_appraisals.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_cwid', XMLDB_KEY_FOREIGN, ['courseworkid'], 'coursework', ['id']);
        $table->add_key('fk_mbyuid', XMLDB_KEY_FOREIGN, ['modifiedbyuserid'], 'user', ['id']);

        // Conditionally launch create table for coursework_moderator_appraisals.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026082701, 'coursework');
    }

    if ($oldversion < 2026101300) {
        // Define field representativerecommendations to be added to coursework_moderator_appraisals.
        $table = new xmldb_table('coursework_moderator_appraisals');
        $field = new xmldb_field('representativerecommendations', XMLDB_TYPE_TEXT, null, null, null, null, null, 'representative');

        // Conditionally launch add field representativerecommendations.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026101300, 'coursework');
    }

    if ($oldversion < 2026101303) {
        // Make plugin config settings consistent with the plugin name.
        $DB->execute("UPDATE {config_plugins} SET plugin = 'mod_coursework' WHERE plugin = 'coursework'");
        // Move core settings to plugin settings table.
        $likesql = $DB->sql_like('name', ':plugin', false);
        $settings = $DB->get_records_sql("SELECT * FROM {config} WHERE {$likesql}", [
            'plugin' => $DB->sql_like_escape('coursework_') . '%',
        ]);
        foreach ($settings as $setting) {
            $name = str_replace('coursework_', '', $setting->name);
            set_config($name, $setting->value, 'mod_coursework');
            unset_config($setting->name);
        }
        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026101303, 'coursework');
    }

    if ($oldversion < 2026110300) {
        foreach (
            [
                'coursework_submissions',
                'coursework_allocation_pairs',
                'coursework_mod_set_members',
                'coursework_extensions',
                'coursework_sample_set_mbrs',
                'coursework_person_deadlines',

            ] as $tablename
        ) {
            $table = new xmldb_table($tablename);
            $field = new xmldb_field('allocatableuser');
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
            $field = new xmldb_field('allocatablegroup');
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
        }
        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026110300, 'coursework');
    }

    if ($oldversion < 2026110301) {
        // Define field isautomatic to be added to coursework_feedbacks.
        $table = new xmldb_table('coursework_feedbacks');
        $field = new xmldb_field('isautomatic', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'finalised');

        // Conditionally launch add field isautomatic.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Update existing feedback records with a 0 lasteditedbyuser, which means it should be an automatic feedback.
        $DB->set_field('coursework_feedbacks', 'isautomatic', 1, [
            'lasteditedbyuser' => 0,
        ]);

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026110301, 'coursework');
    }

    if ($oldversion < 2026110900) {
        // Define field internalcomment to be added to coursework_feedbacks.
        $table = new xmldb_table('coursework_feedbacks');
        $field = new xmldb_field('internalcomment', XMLDB_TYPE_TEXT, null, null, null, null, null, 'finalised');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('internalcommentformat', XMLDB_TYPE_INTEGER, 1, null, true, null, 1, 'internalcomment');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026110900, 'coursework');
    }

    if ($oldversion < 2026111100) {
        $table = new xmldb_table('coursework');

        foreach (['processenrol', 'processunenrol'] as $field) {
            $upgradefield = new xmldb_field($field);

            if ($dbman->field_exists($table, $upgradefield)) {
                // Any courseworks still flagged for reallocation by the old scheduled tasks need an adhoc task
                // queued instead, otherwise the pending reallocation would be lost when the field is dropped.
                $courseworkids = $DB->get_fieldset_select('coursework', 'id', "$field = 1");
                foreach ($courseworkids as $courseworkid) {
                    $task = new \mod_coursework\task\process_auto_allocations_task($courseworkid);
                    \core\task\manager::queue_adhoc_task($task, true);
                }

                $dbman->drop_field($table, $upgradefield);
            }
        }

        upgrade_mod_savepoint(true, 2026111100, 'coursework');
    }

    if ($oldversion < 2026111600) {
        // Change the default for coursework.maxbytes from 100000 to 0 (use the course limit).
        $table = new xmldb_table('coursework');
        $field = new xmldb_field('maxbytes', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'blindmarking');
        $dbman->change_field_default($table, $field);

        // Before CTP-4979 the maxbytes field was disabled when Turnitin was enabled, so it wasn't submitted and the
        // old column default of 100000 bytes (97.7 KB) was stored. The settings form can't produce this value, so
        // reset these instances to use the course limit.
        $DB->set_field('coursework', 'maxbytes', 0, ['maxbytes' => 100000]);

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026111600, 'coursework');
    }

    if ($oldversion < 2026120800) {
        // Drop the unused coursework_feedbacks.markernumber field.
        $table = new xmldb_table('coursework_feedbacks');
        $field = new xmldb_field('markernumber');

        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        // Coursework savepoint reached.
        upgrade_mod_savepoint(true, 2026120800, 'coursework');
    }

    // Always needs to return true.
    return true;
}
