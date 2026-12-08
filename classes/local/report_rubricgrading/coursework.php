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

namespace mod_coursework\local\report_rubricgrading;

use core\lang_string;
use core_reportbuilder\local\report\column;
use mod_coursework\candidateprovider_manager;
use mod_coursework\grading_report;
use mod_coursework\grading_table_row_base;
use mod_coursework\models\feedback;
use mod_coursework\render_helpers\grading_report\data\marking_cell_data;
use stdClass;
use xmldb_table;

defined('MOODLE_INTERNAL') || die();

// Not included when exporting a reportbuilder report.
require_once($CFG->dirroot . '/grade/grading/lib.php');

/**
 * Implementation of coursework support for rubricgrading report.
 *
 * This assumes the rubricgrading plugin is installed, but this class won't ever be loaded if that plugin is not
 * installed, so we don't need a hard dependency on it.
 *
 * @package    mod_coursework
 * @author     Conn Warwicker <conn.warwicker@catalyst-eu.net>
 * @copyright  2026 onwards Catalyst IT EU {@link https://catalyst-eu.net}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class coursework extends \report_rubricgrading\local\plugin_base {
    /** @var \mod_coursework\models\coursework Coursework object */
    protected \mod_coursework\models\coursework $coursework;

    /**
     * Get the coursework object, loading it on first use.
     * @return \mod_coursework\models\coursework
     */
    protected function get_coursework(): \mod_coursework\models\coursework {
        if (!isset($this->coursework)) {
            $this->coursework = \mod_coursework\models\coursework::get_from_id($this->cm->instance);
        }
        return $this->coursework;
    }

    #[\Override]
    protected function load_grading_manager(): void {
        $this->gradingmanager = get_grading_manager($this->cm->context, 'mod_coursework', 'submissions');
    }

    /**
     * Get an SQL condition restricting the given user alias to users enrolled on the coursework's course.
     *
     * Relies on the course_modules table being aliased as "cm" in the outer query.
     *
     * @param string $useralias Alias of the user table in the outer query.
     * @return string
     */
    protected function get_sql_enrolled(string $useralias): string {
        return "EXISTS (
                    SELECT 1
                      FROM {user_enrolments} ue
                      JOIN {enrol} e ON e.id = ue.enrolid
                     WHERE ue.userid = {$useralias}.id
                       AND e.courseid = cm.course
                       AND ue.status = 0
                )";
    }

    #[\Override]
    protected function get_sql_rubric(): string {
        global $DB;
        $id = "CASE WHEN cws.allocatabletype = 'group' THEN " .
            $DB->sql_concat($DB->sql_cast_to_char('grf.id'), "'_'", $DB->sql_cast_to_char('gmem.userid')) .
            " ELSE " . $DB->sql_cast_to_char('grf.id') . " END AS id";
        return "SELECT
                      {$id},
                      cwf.grade,
                      cw.grade               AS gradeoutof,
                      cwf.feedbackcomment    AS overallfeedback,
                      cwf.markernumber,
                      cwf.stageidentifier,
                      cwf.timemodified       AS timegraded,
                      cwf.id                 AS feedbackid,
                      stu.id                 AS userid,
                      stu.firstname,
                      stu.lastname,
                      stu.email,
                      stu.username,
                      stu.idnumber,
                      stu.firstnamephonetic,
                      stu.lastnamephonetic,
                      stu.middlename,
                      stu.alternatename,
                      cws.allocatableid,
                      cws.allocatabletype,
                      cws.id                 AS submissionid,
                      grp.name               AS group_name,
                      gstu.id                AS group_member_id,
                      gstu.firstname         AS group_member_firstname,
                      gstu.lastname          AS group_member_lastname,
                      gstu.email             AS group_member_email,
                      gstu.username          AS group_member_username,
                      gstu.idnumber          AS group_member_idnumber,
                      gstu.firstnamephonetic AS group_member_firstnamephonetic,
                      gstu.lastnamephonetic  AS group_member_lastnamephonetic,
                      gstu.middlename        AS group_member_middlename,
                      gstu.alternatename     AS group_member_alternatename,
                      grdr.id                AS grader_id,
                      grdr.firstname         AS grader_firstname,
                      grdr.lastname          AS grader_lastname,
                      grdr.firstnamephonetic AS grader_firstnamephonetic,
                      grdr.lastnamephonetic  AS grader_lastnamephonetic,
                      grdr.middlename        AS grader_middlename,
                      grdr.alternatename     AS grader_alternatename,
                      grc.id                 AS criterionid,
                      gl.score,
                      gl.definition          AS leveldef,
                      grf.remark
                 FROM {gradingform_rubric_fillings}  grf
                 JOIN {gradingform_rubric_criteria}  grc  ON grc.id  = grf.criterionid
                 JOIN {gradingform_rubric_levels}    gl   ON gl.id   = grf.levelid
                 JOIN {grading_instances}            gin  ON gin.id  = grf.instanceid AND gin.status = 1
                 JOIN {coursework_feedbacks}         cwf  ON cwf.id   = gin.itemid
                 JOIN {coursework_submissions}       cws  ON cws.id = cwf.submissionid
                 JOIN {grading_definitions}          gd   ON gd.id   = gin.definitionid
                 JOIN {grading_areas}                ga   ON ga.id   = gd.areaid
                 JOIN {context}                      ctx  ON ctx.id  = ga.contextid
                 JOIN {course_modules}               cm   ON cm.id   = ctx.instanceid AND cm.id  = :cmid
                 JOIN {coursework}                   cw   ON cw.id  = cm.instance
                 JOIN {user}                         grdr ON grdr.id = cwf.assessorid
                 LEFT JOIN {user}                    stu  ON stu.id  = cws.allocatableid AND cws.allocatabletype = 'user'
                 LEFT JOIN {groups}                  grp  ON grp.id = cws.allocatableid AND cws.allocatabletype = 'group'
                 LEFT JOIN {groups_members}          gmem ON gmem.groupid = grp.id
                 LEFT JOIN {user}                    gstu ON gstu.id = gmem.userid
                 WHERE (cws.allocatabletype = 'user' AND stu.deleted = 0 AND {$this->get_sql_enrolled('stu')})
                 OR (cws.allocatabletype = 'group' AND gstu.deleted = 0 AND {$this->get_sql_enrolled('gstu')})
                 ORDER BY stu.lastname, stu.firstname, gstu.lastname, gstu.firstname, cwf.stageidentifier, grc.sortorder";
    }

    #[\Override]
    protected function get_sql_rubric_ranges(): string {
        global $DB;
        $id = "CASE WHEN cws.allocatabletype = 'group' THEN " .
            $DB->sql_concat($DB->sql_cast_to_char('grf.id'), "'_'", $DB->sql_cast_to_char('gmem.userid')) .
            " ELSE " . $DB->sql_cast_to_char('grf.id') . " END AS id";
        return "SELECT
                      {$id},
                      cwf.grade,
                      cw.grade               AS gradeoutof,
                      cwf.feedbackcomment    AS overallfeedback,
                      cwf.markernumber,
                      cwf.stageidentifier,
                      cwf.timemodified       AS timegraded,
                      cwf.id                 AS feedbackid,
                      stu.id                 AS userid,
                      stu.firstname,
                      stu.lastname,
                      stu.email,
                      stu.username,
                      stu.idnumber,
                      stu.firstnamephonetic,
                      stu.lastnamephonetic,
                      stu.middlename,
                      stu.alternatename,
                      cws.allocatableid,
                      cws.allocatabletype,
                      cws.id                 AS submissionid,
                      grp.name               AS group_name,
                      gstu.id                AS group_member_id,
                      gstu.firstname         AS group_member_firstname,
                      gstu.lastname          AS group_member_lastname,
                      gstu.email             AS group_member_email,
                      gstu.username          AS group_member_username,
                      gstu.idnumber          AS group_member_idnumber,
                      gstu.firstnamephonetic AS group_member_firstnamephonetic,
                      gstu.lastnamephonetic  AS group_member_lastnamephonetic,
                      gstu.middlename        AS group_member_middlename,
                      gstu.alternatename     AS group_member_alternatename,
                      grdr.id                AS grader_id,
                      grdr.firstname         AS grader_firstname,
                      grdr.lastname          AS grader_lastname,
                      grdr.firstnamephonetic AS grader_firstnamephonetic,
                      grdr.lastnamephonetic  AS grader_lastnamephonetic,
                      grdr.middlename        AS grader_middlename,
                      grdr.alternatename     AS grader_alternatename,
                      grc.id                 AS criterionid,
                      grf.grade              AS score,                                                                                                                                                                                         
                      gl.definition          AS leveldef,
                      grf.remark
                 FROM {gradingform_rubric_ranges_f}  grf
                 JOIN {gradingform_rubric_ranges_c}  grc  ON grc.id  = grf.criterionid
                 JOIN {gradingform_rubric_ranges_l}  gl   ON gl.id   = grf.levelid
                 JOIN {grading_instances}            gin  ON gin.id  = grf.instanceid AND gin.status = 1
                 JOIN {coursework_feedbacks}         cwf  ON cwf.id   = gin.itemid
                 JOIN {coursework_submissions}       cws  ON cws.id = cwf.submissionid
                 JOIN {grading_definitions}          gd   ON gd.id   = gin.definitionid
                 JOIN {grading_areas}                ga   ON ga.id   = gd.areaid
                 JOIN {context}                      ctx  ON ctx.id  = ga.contextid
                 JOIN {course_modules}               cm   ON cm.id   = ctx.instanceid AND cm.id  = :cmid
                 JOIN {coursework}                   cw   ON cw.id  = cm.instance
                 JOIN {user}                         grdr ON grdr.id = cwf.assessorid
                 LEFT JOIN {user}                    stu  ON stu.id  = cws.allocatableid AND cws.allocatabletype = 'user'
                 LEFT JOIN {groups}                  grp  ON grp.id = cws.allocatableid AND cws.allocatabletype = 'group'
                 LEFT JOIN {groups_members}          gmem ON gmem.groupid = grp.id
                 LEFT JOIN {user}                    gstu ON gstu.id = gmem.userid
                 WHERE (cws.allocatabletype = 'user' AND stu.deleted = 0 AND {$this->get_sql_enrolled('stu')})
                 OR (cws.allocatabletype = 'group' AND gstu.deleted = 0 AND {$this->get_sql_enrolled('gstu')})
                 ORDER BY stu.lastname, stu.firstname, gstu.lastname, gstu.firstname, cwf.stageidentifier, grc.sortorder";
    }

    #[\Override]
    protected function get_sql_guide(): string {
        global $DB;
        $id = "CASE WHEN cws.allocatabletype = 'group' THEN " .
            $DB->sql_concat($DB->sql_cast_to_char('grf.id'), "'_'", $DB->sql_cast_to_char('gmem.userid')) .
            " ELSE " . $DB->sql_cast_to_char('grf.id') . " END AS id";
        return "SELECT
                      {$id},
                      cwf.grade,
                      cw.grade               AS gradeoutof,
                      cwf.feedbackcomment    AS overallfeedback,
                      cwf.markernumber,
                      cwf.stageidentifier,
                      cwf.timemodified       AS timegraded,
                      cwf.id                 AS feedbackid,
                      stu.id                 AS userid,
                      stu.firstname,
                      stu.lastname,
                      stu.email,
                      stu.username,
                      stu.idnumber,
                      stu.firstnamephonetic,
                      stu.lastnamephonetic,
                      stu.middlename,
                      stu.alternatename,
                      cws.allocatableid,
                      cws.allocatabletype,
                      cws.id                 AS submissionid,
                      grp.name               AS group_name,
                      gstu.id                AS group_member_id,
                      gstu.firstname         AS group_member_firstname,
                      gstu.lastname          AS group_member_lastname,
                      gstu.email             AS group_member_email,
                      gstu.username          AS group_member_username,
                      gstu.idnumber          AS group_member_idnumber,
                      gstu.firstnamephonetic AS group_member_firstnamephonetic,
                      gstu.lastnamephonetic  AS group_member_lastnamephonetic,
                      gstu.middlename        AS group_member_middlename,
                      gstu.alternatename     AS group_member_alternatename,
                      grdr.id                AS grader_id,
                      grdr.firstname         AS grader_firstname,
                      grdr.lastname          AS grader_lastname,
                      grdr.firstnamephonetic AS grader_firstnamephonetic,
                      grdr.lastnamephonetic  AS grader_lastnamephonetic,
                      grdr.middlename        AS grader_middlename,
                      grdr.alternatename     AS grader_alternatename,
                      grc.id                 AS criterionid,
                      grf.score,
                      grf.remark
                 FROM {gradingform_guide_fillings}   grf
                 JOIN {gradingform_guide_criteria}   grc  ON grc.id  = grf.criterionid
                 JOIN {grading_instances}            gin  ON gin.id  = grf.instanceid AND gin.status = 1
                 JOIN {coursework_feedbacks}         cwf  ON cwf.id   = gin.itemid
                 JOIN {coursework_submissions}       cws  ON cws.id = cwf.submissionid
                 JOIN {grading_definitions}          gd   ON gd.id   = gin.definitionid
                 JOIN {grading_areas}                ga   ON ga.id   = gd.areaid
                 JOIN {context}                      ctx  ON ctx.id  = ga.contextid
                 JOIN {course_modules}               cm   ON cm.id   = ctx.instanceid AND cm.id  = :cmid
                 JOIN {coursework}                   cw   ON cw.id  = cm.instance
                 JOIN {user}                         grdr ON grdr.id = cwf.assessorid
                 LEFT JOIN {user}                    stu  ON stu.id  = cws.allocatableid AND cws.allocatabletype = 'user'
                 LEFT JOIN {groups}                  grp  ON grp.id = cws.allocatableid AND cws.allocatabletype = 'group'
                 LEFT JOIN {groups_members}          gmem ON gmem.groupid = grp.id
                 LEFT JOIN {user}                    gstu ON gstu.id = gmem.userid
                 WHERE (cws.allocatabletype = 'user' AND stu.deleted = 0 AND {$this->get_sql_enrolled('stu')})
                 OR (cws.allocatabletype = 'group' AND gstu.deleted = 0 AND {$this->get_sql_enrolled('gstu')})
                 ORDER BY stu.lastname, stu.firstname, gstu.lastname, gstu.firstname, cwf.stageidentifier, grc.sortorder";
    }

    #[\Override]
    public function get_row_key(stdClass $row): mixed {
        return $row->userid . '_' . $row->feedbackid;
    }

    #[\Override]
    public function add_report_fields(xmldb_table $xmldbtable): void {
        $xmldbtable->add_field('stageidentifier', XMLDB_TYPE_CHAR, '100');
        $xmldbtable->add_field('submissionid', XMLDB_TYPE_INTEGER, '10');
        $xmldbtable->add_field('feedbackid', XMLDB_TYPE_INTEGER, '10');
        $xmldbtable->add_field('realstageidentifier', XMLDB_TYPE_CHAR, '100');
    }

    #[\Override]
    public function add_row_data(stdClass $row, stdClass &$pivotrow): void {
        if (preg_match('/^assessor_(\d+)$/', $row->stageidentifier, $matches)) {
            $pivotrow->stageidentifier = get_string('markernumber', 'mod_coursework', $matches[1]);
        } else if (preg_match('/^final_agreed_(\d+)$/', $row->stageidentifier)) {
            $pivotrow->stageidentifier = get_string('finalagreed', 'mod_coursework');
        } else {
            $pivotrow->stageidentifier = $row->stageidentifier;
        }
        $pivotrow->submissionid = $row->submissionid ?? null;
        $pivotrow->feedbackid = $row->feedbackid ?? null;
        $pivotrow->realstageidentifier = $row->stageidentifier ?? '';
    }

    #[\Override]
    public function add_report_columns(): array {
        return [
            [
                'stageidentifier',
                new lang_string('type', 'mod_coursework'),
                column::TYPE_TEXT,
            ],
        ];
    }

    #[\Override]
    public function alter(stdClass &$row): bool {
        $coursework = $this->get_coursework();

        if (!PHPUNIT_TEST) {
            $feedback = feedback::get_from_id($row->feedbackid);
            $submission = $feedback->get_submission();

            // Can the user see all rows?
            $canseeallrows = grading_report::can_see_all_rows($coursework);
            $canseethisrow = grading_table_row_base::is_user_row_visible($coursework, $submission, $row->allocatableid, $row->allocatabletype);
            if (!$canseeallrows && !$canseethisrow) {
                return false;
            }
        }

        if ($row->allocatabletype === 'group') {
            $row->userid = $row->group_member_id;
            $row->firstname = $row->group_member_firstname;
            $row->lastname = $row->group_member_lastname;
            $row->email = $row->group_member_email;
            $row->username = $row->group_member_username;
            $row->idnumber = $row->group_member_idnumber;
            $row->firstnamephonetic = $row->group_member_firstnamephonetic;
            $row->lastnamephonetic = $row->group_member_lastnamephonetic;
            $row->middlename = $row->group_member_middlename;
            $row->alternatename = $row->group_member_alternatename;
        }

        // Are student names hidden?
        if ($coursework->hide_student_identities()) {
            $row->firstname = '';
            $row->lastname = '';
            $row->firstnamephonetic = '';
            $row->lastnamephonetic = '';
            $row->middlename = '';
            $row->alternatename = '';
            $row->email = '';
            $row->idnumber = '';
            $row->username = '';
            if (get_config('mod_coursework', 'use_candidate_numbers_for_hidden_name')) {
                $row->fullname = candidateprovider_manager::instance()->get_candidate_number($coursework->get_course_id(), $row->userid) ??
                    get_string('hidden', 'mod_coursework');
            } else {
                $row->fullname = get_string('hidden', 'mod_coursework');
            }
        }

        if (!PHPUNIT_TEST) {
            // Are marker names hidden?
            $canseeothermarkerdetails = $feedback->can_show($feedback->get_coursework(), $submission);
            $marker = marking_cell_data::create_marker_data_static($row->grader_id, $row->markernumber, $canseeothermarkerdetails);
            $row->graderfullname = $marker->markername;
        }
        return true;
    }

    #[\Override]
    public function override_column(string $name, column $column, string $alias): bool {
        $coursework = $this->get_coursework();
        if ($name == 'grade' || preg_match('/^crit\d+_score$/', $name)) {
            $column
                ->add_fields("{$alias}.submissionid, {$alias}.feedbackid, {$alias}.realstageidentifier")
                ->add_callback(static function (?float $grade, stdClass $row) use ($coursework, $name): string {
                    $feedback = feedback::get_from_id($row->feedbackid);
                    $canshow = $feedback->can_show($coursework, $feedback->get_submission());
                    $value = ($name === 'grade') ? null : ($grade ?? '');
                    return (string)marking_cell_data::get_mark_for_feedback($coursework, $feedback, $canshow, $value);
                });
        } else if (preg_match('/^(crit\d+_(remark|leveldef)|overallfeedback)$/', $name)) {
            $column
                ->add_fields("{$alias}.feedbackid")
                ->add_callback(static function ($value, stdClass $row) use ($coursework, $name): string {
                $feedback = feedback::get_from_id($row->feedbackid);
                return ($feedback->can_show($feedback->get_coursework(), $feedback->get_submission()) ?
                    $value :
                    get_string('mark_hidden_teacher', 'mod_coursework'));
            });
        }
        return true;
    }
}
