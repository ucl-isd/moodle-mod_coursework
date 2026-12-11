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

namespace mod_coursework\task;

use core\task\scheduled_task;
use mod_coursework\mailer;
use mod_coursework\models\coursework;
use mod_coursework\models\submission;

/**
 * Reminder notifications scheduled task.
 *
 * @package   mod_coursework
 * @author    Conn Warwicker <conn.warwicker@catalyst-eu.net>
 * @copyright 2026 onwards Catalyst IT EU {@link https://catalyst-eu.net}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reminders_task extends scheduled_task {
    /** @var string Reminder type for initial marking deadlines. */
    public const TYPE_INITIAL = 'initial';

    /** @var string Reminder type for agreed marking deadlines. */
    public const TYPE_AGREED = 'agreed';

    /** @var string Period key for deadlines due today (within the next 24 hours). */
    public const PERIOD_TODAY = 'today';

    /** @var string Period key for deadlines due within the next UPCOMING_DAYS days (excluding today). */
    public const PERIOD_UPCOMING = 'upcoming';

    /** @var int Number of days ahead to look for upcoming deadlines. */
    public const UPCOMING_DAYS = 5;

    /** @var string Capability which identifies a manager on an activity, who is reminded about all submissions. */
    public const MANAGER_CAPABILITY = 'mod/coursework:administergrades';

    /** @var array Cache of activity-wide unmarked counts, keyed by type then coursework id. */
    private array $totalunmarked = [];

    #[\Override]
    public function get_name(): string {
        return get_string('task:reminders', 'mod_coursework');
    }

    #[\Override]
    public function execute(): void {
        $now = time();
        $endoftoday = strtotime('+1 day', $now);
        $endofupcoming = strtotime('+' . self::UPCOMING_DAYS . ' days', $now);

        // Windows are non-overlapping, so a deadline only ever appears once in the email.
        $windows = [
            self::PERIOD_TODAY => [$now, $endoftoday],
            self::PERIOD_UPCOMING => [$endoftoday + 1, $endofupcoming],
        ];

        // Build up all the reminder data per user, so each user only gets a single email.
        $data = [];
        foreach ([self::TYPE_INITIAL, self::TYPE_AGREED] as $type) {
            foreach ($windows as $period => [$from, $to]) {
                foreach ($this->get_reminder_data($type, $from, $to) as $userid => $activities) {
                    $data[$userid][$type][$period] = $activities;
                }
            }
        }

        foreach ($data as $userid => $userdata) {
            mailer::queue(
                'marking_reminder',
                null,
                null,
                $userid,
                null,
                [
                    'data' => $userdata,
                    'upcomingdays' => self::UPCOMING_DAYS,
                ]
            );
        }
    }

    /**
     * Find the users who need reminding about a given type of marking deadline within a time window.
     *
     * Markers are reminded about the submissions they are responsible for (their allocated ones, if allocation is
     * enabled). Managers (users with the MANAGER_CAPABILITY) are reminded about all submissions on the activity.
     *
     * @param string $type One of the TYPE_ constants.
     * @param int $from Start of the deadline window (inclusive).
     * @param int $to End of the deadline window (inclusive).
     * @return array Keyed by user id, then coursework id, containing ['unmarked' => int], plus for managers on
     *               activities with allocation enabled, 'markers' => list of ['userid' => int, 'unmarked' => int].
     */
    private function get_reminder_data(string $type, int $from, int $to): array {
        global $DB;

        if ($type === self::TYPE_AGREED) {
            $field = 'agreedgrademarkingdeadline';
            $capabilities = ['mod/coursework:addagreedgrade', 'mod/coursework:addallocatedagreedgrade'];
        } else {
            $field = 'initialmarkingdeadline';
            $capabilities = 'mod/coursework:addinitialgrade';
        }

        $activities = $DB->get_records_select(
            'coursework',
            "{$field} >= ? AND {$field} <= ?",
            [$from, $to],
            'id',
            'id, course'
        );

        $data = [];
        $courses = [];

        foreach ($activities as $activity) {
            $coursework = coursework::get_from_id($activity->id);
            if (!array_key_exists($activity->course, $courses)) {
                $courses[$activity->course] = get_course($activity->course);
            }

            $context = \core\context\module::instance($coursework->get_course_module()->id);
            $markers = get_users_by_capability($context, $capabilities);
            $managers = get_users_by_capability($context, self::MANAGER_CAPABILITY, 'u.id');

            // If either the course or the users is empty for some reason, just skip this activity.
            if (!$courses[$activity->course] || (!$markers && !$managers)) {
                continue;
            }

            $markerdata = [];
            if ($markers) {
                if ($type === self::TYPE_AGREED) {
                    $markerdata = $this->get_data_for_agreed_marking_deadline_reminders($coursework, $markers);
                } else {
                    $markerdata = $this->get_data_for_initial_marking_deadline_reminders($coursework, $markers);
                }
            }

            // Managers see the count for all submissions on the activity. This covers everything a marker would see,
            // so it takes precedence for any user who is both a manager and a marker.
            $managerdata = $this->get_data_for_manager_reminders($type, $coursework, $managers);

            // With allocation enabled, managers also get a breakdown of the marking outstanding per marker.
            if ($managerdata && $coursework->allocationenabled) {
                $breakdown = $this->get_marker_breakdown($markerdata);
                foreach ($managerdata as $userid => $userdata) {
                    $managerdata[$userid]['markers'] = $breakdown;
                    $managerdata[$userid]['unallocated'] = $this->count_all_unallocated($coursework);
                }
            }

            $activitydata = $managerdata + $markerdata;

            foreach ($activitydata as $userid => $userdata) {
                if ($userdata['unmarked'] > 0) {
                    $data[$userid][$activity->id] = $userdata;
                }
            }
        }

        return $data;
    }

    /**
     * Count the number of finaised submissions which are not yet allocated to a marker.
     * @param coursework $coursework
     * @return int
     */
    private function count_all_unallocated(coursework $coursework): int {
        global $DB;
        return $DB->count_records_sql("
            SELECT COUNT(s.id)
              FROM {coursework_submissions} s
         LEFT JOIN {coursework_allocation_pairs} ap ON (ap.allocatabletype = s.allocatabletype AND ap.allocatableid = s.allocatableid)
             WHERE s.courseworkid = :coursework
               AND s.finalisedstatus = :finalisedstatus
               AND ap.id IS NULL
       ", [
            'coursework' => $coursework->id,
            'finalisedstatus' => submission::FINALISED_STATUS_FINALISED,
        ]);
    }

    /**
     * For a given activity, find out how many submissions each manager needs reminding about.
     * Managers are reminded about all submissions on the activity, regardless of marker allocation.
     * @param string $type One of the TYPE_ constants.
     * @param coursework $coursework
     * @param array $managers
     * @return array Keyed by user id, containing ['unmarked' => int].
     */
    private function get_data_for_manager_reminders(string $type, coursework $coursework, array $managers): array {
        if (!$managers) {
            return [];
        }
        $unmarked = $this->count_all_unmarked($type, $coursework);
        $return = [];
        foreach ($managers as $manager) {
            $return[$manager->id] = ['unmarked' => $unmarked];
        }
        return $return;
    }

    /**
     * Build the per-marker breakdown of outstanding marking, for markers who still have something to mark.
     * This is a list rather than keyed by user id, so it survives being JSON encoded into the adhoc task.
     * @param array $markerdata Keyed by user id, containing ['unmarked' => int].
     * @return array List of ['userid' => int, 'unmarked' => int].
     */
    private function get_marker_breakdown(array $markerdata): array {
        $breakdown = [];
        foreach ($markerdata as $userid => $userdata) {
            if ($userdata['unmarked'] > 0) {
                $breakdown[] = ['userid' => (int)$userid, 'unmarked' => (int)$userdata['unmarked']];
            }
        }
        return $breakdown;
    }

    /**
     * Count all the submissions on an activity which still need marking for the given reminder type.
     * @param string $type One of the TYPE_ constants.
     * @param coursework $coursework
     * @return int
     */
    private function count_all_unmarked(string $type, coursework $coursework): int {
        if (!isset($this->totalunmarked[$type][$coursework->id])) {
            $this->totalunmarked[$type][$coursework->id] = ($type === self::TYPE_AGREED)
                ? $this->count_all_unmarked_agreed($coursework)
                : $this->count_all_unmarked_initial($coursework);
        }
        return $this->totalunmarked[$type][$coursework->id];
    }

    /**
     * Count the unique finalised submissions on an activity which are still missing any of their initial marks.
     * Draft marks don't count as marked. If sampling is enabled, only the stages in the sample are required.
     * @param coursework $coursework
     * @return int
     */
    private function count_all_unmarked_initial(coursework $coursework): int {
        $submissions = submission::find_all([
            'courseworkid' => $coursework->id,
            'finalisedstatus' => submission::FINALISED_STATUS_FINALISED,
        ]);
        $unmarked = 0;
        foreach ($submissions as $submission) {
            $marked = array_filter(
                $submission->get_assessor_feedbacks(),
                fn($feedback) => $feedback->finalised && str_starts_with($feedback->stageidentifier, 'assessor_')
            );
            if (count($marked) < $submission->max_number_of_feedbacks()) {
                $unmarked++;
            }
        }
        return $unmarked;
    }

    /**
     * Count all the finalised submissions on an activity without a finalised agreed mark.
     * @param coursework $coursework
     * @return int
     */
    private function count_all_unmarked_agreed(coursework $coursework): int {
        global $DB;
        return $DB->count_records_sql("
            SELECT COUNT(DISTINCT s.id)
              FROM {coursework_submissions} s
             WHERE s.courseworkid = :courseworkid
                   AND s.finalisedstatus = :finalisedstatus
                   AND NOT EXISTS (
                       SELECT 1
                         FROM {coursework_feedbacks} f
                        WHERE f.submissionid = s.id
                          AND f.stageidentifier = :stageidentifier
                          AND f.finalised = :feedbackfinalised
                   )
        ", [
            'courseworkid' => $coursework->id,
            'finalisedstatus' => submission::FINALISED_STATUS_FINALISED,
            'stageidentifier' => 'final_agreed_1',
            'feedbackfinalised' => 1,
        ]);
    }

    /**
     * For a given activity on a course, find out which users need initial marking reminders, and for how many submissions.
     * @param coursework $coursework
     * @param array $users
     * @return array
     */
    private function get_data_for_initial_marking_deadline_reminders(coursework $coursework, array $users): array {
        global $DB;

        $return = [];

        // If we are using marker allocation, we want to specifically use those markers and their unmarked submissions.
        if ($coursework->allocationenabled) {
            // Find submissions still to be marked by each user.
            foreach ($users as $user) {
                $unmarked = $DB->count_records_sql("
                SELECT COUNT(s.id) as total
                  FROM {coursework_allocation_pairs} ap
                  JOIN {coursework_submissions} s ON (
                            s.courseworkid = ap.courseworkid
                            AND s.allocatabletype = ap.allocatabletype
                            AND s.allocatableid = ap.allocatableid
                      )
             LEFT JOIN {coursework_feedbacks} f ON (f.submissionid = s.id AND f.stageidentifier = ap.stageidentifier)
                 WHERE ap.courseworkid = :courseworkid
                       AND ap.assessorid = :assessorid
                       AND (f.id IS NULL OR f.finalised = 0)
                       AND s.finalisedstatus = :finalisedstatus
            ", [
                    'courseworkid' => $coursework->id,
                    'assessorid' => $user->id,
                    'finalisedstatus' => submission::FINALISED_STATUS_FINALISED,
                ]);
                $return[$user->id] = [
                    'unmarked' => $unmarked,
                ];
            }
        } else {
            // We can just use all the markers.
            $unmarked = $this->count_all_unmarked(self::TYPE_INITIAL, $coursework);
            foreach ($users as $user) {
                $return[$user->id] = [
                    'unmarked' => $unmarked,
                ];
            }
        }
        return $return;
    }

    /**
     * For a given activity on a course, find out which users need agreed-mark reminders, and for how many submissions.
     * @param coursework $coursework
     * @param array $users
     * @return array
     */
    private function get_data_for_agreed_marking_deadline_reminders(coursework $coursework, array $users): array {
        global $DB;

        $return = [];

        // If marker allocation is enabled, count only the ones the marker is allocated to without final agreed mark.
        if ($coursework->allocationenabled) {
            foreach ($users as $user) {
                $unmarked = $DB->count_records_sql("
                    SELECT COUNT(DISTINCT s.id) as total
                      FROM {coursework_allocation_pairs} ap
                      JOIN {coursework_submissions} s ON (
                           s.courseworkid = ap.courseworkid
                           AND s.allocatabletype = ap.allocatabletype
                           AND s.allocatableid = ap.allocatableid
                         )
                 LEFT JOIN {coursework_feedbacks} f ON (
                           f.submissionid = s.id
                           AND f.stageidentifier = :stageidentifier
                         )
                     WHERE ap.courseworkid = :courseworkid
                           AND ap.assessorid = :assessorid
                           AND (f.id IS NULL OR f.finalised = 0)
                           AND s.finalisedstatus = :finalisedstatus
                ", [
                    'courseworkid' => $coursework->id,
                    'assessorid' => $user->id,
                    'stageidentifier' => 'final_agreed_1',
                    'finalisedstatus' => submission::FINALISED_STATUS_FINALISED,
                ]);

                $return[$user->id] = ['unmarked' => $unmarked];
            }
            return $return;
        }

        // Otherwise, count any submissions on the coursework without the agreed final mark.
        $total = $this->count_all_unmarked(self::TYPE_AGREED, $coursework);

        foreach ($users as $user) {
            $return[$user->id] = ['unmarked' => $total];
        }

        return $return;
    }
}
