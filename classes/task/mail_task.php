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
use mod_coursework\mailer;
use mod_coursework\models\coursework;
use mod_coursework\models\submission;
use mod_coursework\models\user;

/**
 * Adhoc task to process emails from coursework.
 *
 * @package   mod_coursework
 * @author    Conn Warwicker <conn.warwicker@catalyst-eu.net>
 * @copyright 2026 onwards Catalyst IT EU {@link https://catalyst-eu.net}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mail_task extends \core\task\adhoc_task {
    /** @var array Storage of data we don't want to keep loading again and again. */
    private array $loadeddata = [];

    /**
     * Execute the task.
     */
    public function execute(): void {
        $data = $this->get_custom_data();

        // Type must always be set.
        if (!isset($data->type)) {
            mtrace('Task is missing required custom data');
            return;
        }

        // Coursework must be set unless we're doing the marker reminders.
        if ($data->type !== 'marking_reminder') {
            if (!isset($data->coursework)) {
                mtrace('Task is missing required custom data');
                return;
            }
            $coursework = coursework::get_from_id($data->coursework);
            if (!$coursework) {
                mtrace("Coursework {$data->coursework} no longer exists, skipping {$data->type} notification.");
                return;
            }
        }

        // Work out which type of mail task we're doing.
        switch ($data->type) {
            case 'submission_receipt':
                if (!isset($data->submission, $data->user)) {
                    mtrace('Task is missing required custom data');
                    return;
                }
                $submission = $this->load_submission($data->submission);
                $user = $this->load_user($data->user);
                if (!$submission || !$user) {
                    return;
                }
                $this->send_submission_receipt($coursework, $submission, $user);
                break;
            case 'feedback':
                if (!isset($data->submission)) {
                    mtrace('Task is missing required custom data');
                    return;
                }
                $submission = $this->load_submission($data->submission);
                if (!$submission) {
                    return;
                }
                $this->send_feedback_notification($coursework, $submission);
                break;
            case 'deadline_reminder':
                if (!isset($data->user, $data->extra->deadline)) {
                    mtrace('Task is missing required custom data');
                    return;
                }
                $user = $this->load_user($data->user);
                if (!$user) {
                    return;
                }
                $user->deadline = $data->extra->deadline;
                $this->send_deadline_reminder($coursework, $user, $data);
                break;
            case 'submission_notification':
                if (!isset($data->user)) {
                    mtrace('Task is missing required custom data');
                    return;
                }
                $user = $this->load_user($data->user);
                if (!$user) {
                    return;
                }
                $this->send_submission_notification($coursework, $user);
                break;
            case 'marking_reminder':
                if (!isset($data->user, $data->extra->data)) {
                    mtrace('Task is missing required custom data');
                    return;
                }
                $user = $this->load_user($data->user);
                if (!$user) {
                    return;
                }
                $this->send_marking_reminder($user, $data->extra);
                break;
            default:
                throw new \coding_exception('Unknown type');
        }
    }

    /**
     * Load the user.
     * @param int $userid
     * @return user|null
     */
    private function load_user(int $userid): ?user {
        $user = user::get_from_id($userid);
        if (!$user) {
            mtrace("User {$userid} no longer exists, skipping notification.");
        }
        return $user;
    }

    /**
     * Load the submission.
     * @param int $submissionid
     * @return submission|null
     */
    private function load_submission(int $submissionid): ?submission {
        $submission = submission::get_from_id($submissionid);
        if (!$submission) {
            mtrace("Submission {$submissionid} no longer exists, skipping notification.");
        }
        return $submission;
    }

    /**
     * Load coursework object.
     * @param int $courseworkid
     * @return coursework|null
     */
    private function load_coursework(int $courseworkid): ?coursework {
        if (isset($this->loadeddata['coursework'][$courseworkid])) {
            return $this->loadeddata['coursework'][$courseworkid];
        }
        $coursework = coursework::get_from_id($courseworkid);
        if (!$coursework) {
            return null;
        }
        $this->loadeddata['coursework'][$courseworkid] = $coursework;
        return $this->loadeddata['coursework'][$courseworkid];
    }

    /**
     * Send a single summary email to a marker covering all their initial and agreed marking reminders.
     * @param user $user
     * @param \stdClass $extra
     */
    private function send_marking_reminder(user $user, \stdClass $extra): void {
        $upcomingdays = (int)($extra->upcomingdays ?? reminders_task::UPCOMING_DAYS);
        $sections = [];
        foreach ([reminders_task::TYPE_INITIAL, reminders_task::TYPE_AGREED] as $type) {
            foreach ([reminders_task::PERIOD_TODAY, reminders_task::PERIOD_UPCOMING] as $period) {
                $activities = (array)($extra->data->{$type}->{$period} ?? []);
                $list = $this->build_activity_list($activities, $type);
                if ($list === '') {
                    continue;
                }
                $heading = get_string("reminder:email:{$type}:{$period}", 'mod_coursework', $upcomingdays);
                $sections[] = \html_writer::tag('b', $heading) . '<br><br>' . $list . '<br><br>';
            }
        }

        if (!$sections) {
            mtrace("No outstanding marking reminders for user {$user->id}, skipping notification.");
            return;
        }

        $subject = get_string('reminder:email:subject', 'mod_coursework');
        $body = get_string('reminder:email:body', 'mod_coursework', implode('', $sections));
        $mailer = new mailer();
        $mailer->send_marking_reminder($user, $subject, $body);
    }

    /**
     * Build HTML content for activity list.
     * @param array $activitydata Keyed by coursework id, containing the unmarked count.
     * @param string $type One of the reminders_task::TYPE_ constants.
     * @return string
     */
    private function build_activity_list(array $activitydata, string $type): string {
        $activities = [];
        foreach ($activitydata as $courseworkid => $count) {
            $coursework = $this->load_coursework((int)$courseworkid);
            if (!$coursework) {
                continue;
            }
            $count = (object)$count;
            $unmarked = $count->unmarked ?? 0;
            $itemstring = get_string("reminder:email:{$type}:item", 'mod_coursework', $unmarked);
            $activities[] = \html_writer::link(
                new \moodle_url('/mod/coursework/view.php', ['id' => $coursework->get_course_module()->id]),
                format_string($coursework->name),
            ) . $itemstring . $this->build_marker_breakdown($count);
        }
        return implode('<br>', $activities);
    }

    /**
     * Build HTML content for the per-marker breakdown of outstanding marking shown to managers.
     * @param object $data
     * @return string
     */
    private function build_marker_breakdown($data): string {
        $markers = (isset($data->markers)) ? (array)$data->markers : [];
        if (!$markers) {
            return '';
        }
        $rows = [];
        foreach ($markers as $marker) {
            $marker = (object)$marker;
            $user = \core_user::get_user((int)$marker->userid);
            if (!$user || $user->deleted || $user->suspended) {
                continue;
            }
            $a = (object)['name' => fullname($user), 'email' => $user->email, 'count' => (int)$marker->unmarked];
            $identifier = $a->count === 1 ? 'reminder:email:marker:item:single' : 'reminder:email:marker:item';
            $rows[$a->name . '-' . $user->id] = get_string($identifier, 'mod_coursework', $a);
        }

        if (!$rows) {
            return '';
        }
        ksort($rows, SORT_NATURAL | SORT_FLAG_CASE);

        // We also want the unallocated ones listed.
        $rows['unallocated'] = get_string('reminder:email:marker:item:unallocated', 'mod_coursework', ['count' => $data->unallocated]);

        $items = array_map(fn($row) => \html_writer::tag('li', $row), $rows);
        return '<br>' . get_string('reminder:email:markers', 'mod_coursework') .
            \html_writer::tag('ul', implode('', $items));
    }

    /**
     * Send the submission receipt email.
     * @param coursework $coursework
     * @param submission $submission
     * @param user $user
     */
    private function send_submission_receipt(coursework $coursework, submission $submission, user $user): void {
        $notify = $this->get_custom_data()->notify ?? $submission->is_finalised();
        $mailer = new mailer($coursework);
        $mailer->send_submission_receipt($user, $submission, $notify);
    }

    /**
     * Send the feedback notification email.
     * @param coursework $coursework
     * @param submission $submission
     */
    private function send_feedback_notification(coursework $coursework, submission $submission): void {
        $mailer = new mailer($coursework);
        $mailer->send_feedback_notification($submission);
    }

    /**
     * Send the deadline reminder email.
     * @param coursework $coursework
     * @param user $user
     */
    private function send_deadline_reminder(coursework $coursework, user $user, \stdClass $data): void {
        global $DB;
        $mailer = new mailer($coursework);
        if (!$mailer->send_student_deadline_reminder($user)) {
            mtrace("Failed to send deadline reminder to user {$user->id}");
            return;
        }
        $emailreminder = new \stdClass();
        $emailreminder->userid = $user->id;
        $emailreminder->courseworkid = $coursework->id;
        $emailreminder->remindernumber = $data->extra->nextremindernumber;
        $emailreminder->extension = $data->extra->extension;
        $DB->insert_record('coursework_reminder', $emailreminder);
    }

    /**
     * Send the submission notification email.
     * @param coursework $coursework
     * @param user $user
     */
    private function send_submission_notification(coursework $coursework, user $user): void {
        $mailer = new mailer($coursework);
        $mailer->send_submission_notification($user->id());
    }
}
