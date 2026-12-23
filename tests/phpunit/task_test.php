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
 * Unit tests for mod/coursework/classes/task/process_auto_allocations_task.
 *
 * @package    mod_coursework
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Leon Stringer <leon.stringer@ucl.ac.uk>
 */

namespace mod_coursework;

use core\task\manager;
use mod_coursework\task\process_auto_allocations_task;
use mod_coursework\task\mail_task;
use mod_coursework\task\reminders_task;

/**
 * Unit tests for mod/coursework/lib.php.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class task_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // This is required because the email redirection and capture fails under postgres due to transactions.
        $this->preventResetByRollback();
        set_config('process_auto_allocations_sync', 0, 'mod_coursework');
    }

    /**
     * Add a single record for the enrol task to process.
     */
    public function test_process_auto_allocations_tasks(): void {
        global $DB;

        $this->setAdminUser();
        set_config('process_auto_allocations_sync', false, 'mod_coursework');

        $course = $this->getDataGenerator()->create_course();

        $this->assertEmpty(manager::get_adhoc_tasks(process_auto_allocations_task::class));

        $this->getDataGenerator()->create_module('coursework', ['course' => $course->id]);
        $this->assertCount(1, manager::get_adhoc_tasks(process_auto_allocations_task::class));

        $DB->delete_records('task_adhoc');

        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->assertCount(1, manager::get_adhoc_tasks(process_auto_allocations_task::class));

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->assertCount(1, manager::get_adhoc_tasks(process_auto_allocations_task::class));

        $this->runAdhocTasks('\mod_coursework\task\process_auto_allocations_task');
        $this->assertEmpty(manager::get_adhoc_tasks(process_auto_allocations_task::class));

        $enrol = enrol_get_plugin('manual');
        $manualenrol = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
        $enrol->unenrol_user($manualenrol, $teacher->id);
        $this->assertCount(1, manager::get_adhoc_tasks(process_auto_allocations_task::class));
    }

    public function test_reminders_task_sends_initial_marking_reminders_for_markers_with_unmarked_submissions(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        // Create and enrol 3 teachers and 4 students.
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student3 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student4 = $this->getDataGenerator()->create_and_enrol($course, 'student');

        // Create a submission for 2 of the students.
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);
        $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student4->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Confirm that 3 emails were sent (for the 3 teachers).
        $messages = $sink->get_messages();
        $this->assertCount(3, $messages);

        $subjects = array_map(fn($message) => $message->subject, $messages);
        $this->assertContains('Outstanding Moodle Marking: Action Required', $subjects);

        // Confirm that each teacher received the email about 2 submissions needing marking today.
        foreach ($messages as $message) {
            $body = $this->normalise_body($message->body);
            $this->assertStringContainsString('Initial marking due today', $body);
            $this->assertStringContainsString('2 submissions awaiting marking and agreement', $body);
            $this->assertStringNotContainsString('Agreed marking due', $body);
        }
    }

    public function test_reminders_task_ignores_courseworks_outside_the_reminder_window(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $courseworkinwindow = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);
        $courseworkoutsidewindow = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'initialmarkingdeadline' => time() + 7 * DAYSECS,
        ]);

        // Add 2 teachers and 1 student.
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        // Create submissions for both activities.
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $generator->create_submission([
            'courseworkid' => $courseworkinwindow->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $courseworkinwindow);
        $generator->create_submission([
            'courseworkid' => $courseworkoutsidewindow->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $courseworkoutsidewindow);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Confirm that only 2 messages are received (1 per teacher) and they only mention the in-window coursework.
        $messages = $sink->get_messages();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $body = $this->normalise_body($message->body);
            $this->assertStringContainsString($courseworkinwindow->name, $body);
            $this->assertStringNotContainsString($courseworkoutsidewindow->name, $body);
        }
    }

    /**
     * Reminders should only be sent on the day of the deadline and 5 days before it, not on any of the days between.
     *
     * @dataProvider reminder_days_provider
     * @param string $deadline Deadline, relative to now.
     * @param string|null $heading Expected heading in the email, or null if no email should be sent.
     */
    public function test_reminders_task_only_sends_on_deadline_day_and_five_days_before(string $deadline, ?string $heading): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        foreach (['initialmarkingdeadline', 'agreedgrademarkingdeadline'] as $deadlinefield) {
            $coursework = $this->getDataGenerator()->create_module('coursework', [
                'course' => $course->id,
                'allocationenabled' => 0,
                'numberofmarkers' => 2,
                $deadlinefield => strtotime($deadline),
            ]);
            $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => 1,
            ], $coursework);
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();
        if ($heading === null) {
            $this->assertCount(0, $messages);
            return;
        }
        $this->assertCount(1, $messages);
        $body = $this->normalise_body($messages[0]->body);
        $this->assertStringContainsString("Initial marking {$heading}", $body);
        $this->assertStringContainsString("Agreed marking {$heading}", $body);
    }

    /**
     * Data provider for the days on which reminders should and should not be sent.
     * @return array
     */
    public static function reminder_days_provider(): array {
        return [
            'End of yesterday' => ['yesterday 23:59:59', null],
            'Start of today' => ['today 00:00:00', 'due today'],
            'End of today' => ['today 23:59:59', 'due today'],
            'Start of tomorrow' => ['+1 day 00:00:00', null],
            '2 days' => ['+2 days noon', null],
            '3 days' => ['+3 days noon', null],
            'End of 4th day' => ['+4 days 23:59:59', null],
            'Start of 5th day' => ['+5 days 00:00:00', 'due in 5 days'],
            'End of 5th day' => ['+5 days 23:59:59', 'due in 5 days'],
            'Start of 6th day' => ['+6 days 00:00:00', null],
        ];
    }

    public function test_reminders_task_only_sends_to_allocated_markers_when_allocation_is_enabled(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        $markerassigned = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $markerunassigned = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $markerwithfeedback = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        $submission = $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);

        $generator->create_allocation([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'assessorid' => $markerassigned->id,
            'stageidentifier' => 'assessor_1',
        ]);

        $generator->create_allocation([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'assessorid' => $markerwithfeedback->id,
            'stageidentifier' => 'assessor_2',
        ]);

        // Create mark given by just one of the teachers.
        $generator->create_feedback([
            'submissionid' => $submission->id,
            'assessorid' => $markerwithfeedback->id,
            'stageidentifier' => 'assessor_2',
            'grade' => 50,
            'finalised' => 1,
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Confirm that only 1 of the teachers got an email and that it was the one without any feedback given.
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($markerassigned->email, $messages[0]->to);
    }

    public function test_reminders_task_sends_agreed_marking_reminders_for_markers_with_unmarked_agreed_submissions(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('today noon'),
        ]);

        $marker1 = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $marker2 = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $marker3 = $this->getDataGenerator()->create_and_enrol($course, 'manager');

        $students = [
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
        ];

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        foreach ($students as $key => $student) {
            if ($key < 3) {
                $submission = $generator->create_submission([
                    'courseworkid' => $coursework->id,
                    'allocatableid' => $student->id,
                    'allocatabletype' => 'user',
                    'finalisedstatus' => 1,
                ], $coursework);

                $generator->create_feedback([
                    'submissionid' => $submission->id,
                    'assessorid' => $marker1->id,
                    'stageidentifier' => 'assessor_1',
                    'grade' => 50,
                    'finalised' => 1,
                ]);
                $generator->create_feedback([
                    'submissionid' => $submission->id,
                    'assessorid' => $marker2->id,
                    'stageidentifier' => 'assessor_2',
                    'grade' => 55,
                    'finalised' => 1,
                ]);
            }
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();

        // One summary email per marker.
        $this->assertCount(3, $messages);
        foreach ($messages as $message) {
            $body = $this->normalise_body($message->body);
            $this->assertStringContainsString('Agreed marking due today', $body);
            $this->assertStringContainsString('3 submission(s) awaiting agreed final marking', $body);
            $this->assertStringNotContainsString('Agreed marking due in 5 days', $body);
        }
    }

    public function test_reminders_task_ignores_agreed_marking_courseworks_outside_the_reminder_window(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $courseworkinwindow = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('today noon'),
        ]);
        $courseworkoutsidewindow = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => time() + 7 * DAYSECS,
        ]);

        $marker = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        $inwindowsubmission = $generator->create_submission([
            'courseworkid' => $courseworkinwindow->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $courseworkinwindow);

        $generator->create_feedback([
            'submissionid' => $inwindowsubmission->id,
            'assessorid' => $marker->id,
            'stageidentifier' => 'assessor_1',
            'grade' => 50,
            'finalised' => 1,
        ]);

        $outsidewindowsubmission = $generator->create_submission([
            'courseworkid' => $courseworkoutsidewindow->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $courseworkoutsidewindow);

        $generator->create_feedback([
            'submissionid' => $outsidewindowsubmission->id,
            'assessorid' => $marker->id,
            'stageidentifier' => 'assessor_1',
            'grade' => 60,
            'finalised' => 1,
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();

        $this->assertCount(1, $messages);
        $body = $this->normalise_body($messages[0]->body);
        $this->assertStringContainsString('1 submission(s) awaiting agreed final marking', $body);
        $this->assertStringContainsString($courseworkinwindow->name, $body);
        $this->assertStringNotContainsString($courseworkoutsidewindow->name, $body);
    }

    public function test_reminders_task_only_sends_to_allocated_markers_for_agreed_marking_when_allocation_is_enabled(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('today noon'),
        ]);

        // Use teachers who can add allocated agreed marks, as managers are reminded about all submissions.
        $teacherrole = $this->get_role_id('editingteacher');
        assign_capability('mod/coursework:addallocatedagreedgrade', CAP_ALLOW, $teacherrole, \context_system::instance());

        $markerassigned = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $markerunassigned = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $markerwithfeedback = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $submission = $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);

        $generator->create_allocation([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'assessorid' => $markerassigned->id,
            'stageidentifier' => 'assessor_1',
        ]);
        $generator->create_allocation([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'assessorid' => $markerwithfeedback->id,
            'stageidentifier' => 'assessor_2',
        ]);

        $generator->create_feedback([
            'submissionid' => $submission->id,
            'assessorid' => $markerassigned->id,
            'stageidentifier' => 'assessor_1',
            'grade' => 50,
            'finalised' => 1,
        ]);
        $generator->create_feedback([
            'submissionid' => $submission->id,
            'assessorid' => $markerwithfeedback->id,
            'stageidentifier' => 'assessor_2',
            'grade' => 55,
            'finalised' => 1,
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();

        $this->assertCount(2, $messages);
        $this->assertEqualsCanonicalizing(
            [$markerassigned->email, $markerwithfeedback->email],
            array_map(fn($message) => $message->to, $messages)
        );
    }

    public function test_reminders_task_sends_agreed_marking_reminders_for_markers_with_unmarked_agreed_submissions_with_threshold(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('+5 days noon'),
        ]);

        $marker1 = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $marker2 = $this->getDataGenerator()->create_and_enrol($course, 'manager');

        $students = [
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
        ];

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        foreach ($students as $student) {
            $submission = $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => 1,
            ], $coursework);

            $generator->create_feedback([
                'submissionid' => $submission->id,
                'assessorid' => $marker1->id,
                'stageidentifier' => 'assessor_1',
                'grade' => 50,
                'finalised' => 1,
            ]);
            $generator->create_feedback([
                'submissionid' => $submission->id,
                'assessorid' => $marker2->id,
                'stageidentifier' => 'assessor_2',
                'grade' => 55,
                'finalised' => 1,
            ]);
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $body = $this->normalise_body($message->body);
            $this->assertStringContainsString('Agreed marking due in 5 days', $body);
            $this->assertStringContainsString('2 submission(s) awaiting agreed final marking', $body);
            $this->assertStringNotContainsString('Agreed marking due today', $body);
        }
    }

    public function test_reminders_task_sends_single_summary_email_covering_all_reminder_types(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $initialtoday = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'name' => 'Initial today coursework',
            'allocationenabled' => 0,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);
        $initialupcoming = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'name' => 'Initial upcoming coursework',
            'allocationenabled' => 0,
            'initialmarkingdeadline' => strtotime('+5 days noon'),
        ]);
        $agreedtoday = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'name' => 'Agreed today coursework',
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('today noon'),
        ]);
        $agreedupcoming = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'name' => 'Agreed upcoming coursework',
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('+5 days noon'),
        ]);

        // Managers have both the initial and agreed marking capabilities.
        $marker = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        foreach ([$initialtoday, $initialupcoming, $agreedtoday, $agreedupcoming] as $coursework) {
            $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => 1,
            ], $coursework);
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Only one email, containing all four sections.
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($marker->email, $messages[0]->to);
        $this->assertEquals('Outstanding Moodle Marking: Action Required', $messages[0]->subject);

        $body = $this->normalise_body($messages[0]->body);
        $sections = [
            'Initial marking due today' => $initialtoday->name,
            'Initial marking due in 5 days' => $initialupcoming->name,
            'Agreed marking due today' => $agreedtoday->name,
            'Agreed marking due in 5 days' => $agreedupcoming->name,
        ];
        // Each section heading should appear in order, followed by its coursework.
        $offset = 0;
        foreach ($sections as $heading => $name) {
            $headingpos = strpos($body, $heading, $offset);
            $this->assertNotFalse($headingpos, "Missing or out of order section '{$heading}'");
            $namepos = strpos($body, $name, $headingpos);
            $this->assertNotFalse($namepos, "Missing coursework '{$name}' under '{$heading}'");
            $offset = $namepos;
        }
    }

    public function test_reminders_task_sends_initial_marking_reminders_to_managers_for_all_submissions(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        $marker = $this->getDataGenerator()->create_and_enrol(
            $course,
            'editingteacher',
            ['firstname' => 'Steve', 'lastname' => 'Smith']
        );
        $marker2 = $this->getDataGenerator()->create_and_enrol(
            $course,
            'editingteacher',
            ['firstname' => 'Beth', 'lastname' => 'Jones']
        );
        $markerdone = $this->getDataGenerator()->create_and_enrol(
            $course,
            'editingteacher',
            ['firstname' => 'Clarise', 'lastname' => 'Brown']
        );
        $manager = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $students = [
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
        ];

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $submissions = [];
        foreach ($students as $student) {
            $submissions[] = $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => 1,
            ], $coursework);
        }

        // Steve is allocated one student, Beth two, and Clarise one which she has already marked.
        // The manager isn't allocated to any.
        $allocations = [
            [$marker, $students[0]],
            [$marker2, $students[1]],
            [$marker2, $students[2]],
            [$markerdone, $students[0]],
        ];
        foreach ($allocations as [$assessor, $student]) {
            $generator->create_allocation([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'assessorid' => $assessor->id,
                'stageidentifier' => $assessor === $markerdone ? 'assessor_2' : 'assessor_1',
            ]);
        }
        $generator->create_feedback([
            'submissionid' => $submissions[0]->id,
            'assessorid' => $markerdone->id,
            'stageidentifier' => 'assessor_2',
            'grade' => 50,
            'finalised' => 1,
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $this->get_messages_by_recipient($sink->get_messages());
        $this->assertCount(3, $messages);

        // The marker is only reminded about their allocated submission, without any breakdown.
        $body = $this->normalise_body($messages[$marker->email]->body);
        $this->assertStringContainsString('Initial marking due today', $body);
        $this->assertStringContainsString('1 submissions awaiting marking and agreement', $body);
        $this->assertStringNotContainsString('Marker:', $body);

        // The manager is reminded about all submissions on the activity, with a breakdown per marker in name order.
        // The first student's submission still needs Steve's mark, so all 3 submissions need marking.
        // Clarise has nothing left to mark, so isn't included.
        $body = $this->normalise_body($messages[$manager->email]->body);
        $this->assertStringContainsString('Initial marking due today', $body);
        $this->assertStringContainsString($coursework->name, $body);
        $this->assertStringContainsString('3 submissions awaiting marking and agreement', $body);
        $this->assertMatchesRegularExpression(
            '/Marker:.*Beth Jones \(.*?\): 2 submissions.*Steve Smith \(.*?\): 1 submission\b/',
            $body
        );
        $this->assertStringNotContainsString('Clarise', $body);
    }

    public function test_reminders_task_counts_unique_submissions_needing_initial_marking_for_managers(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'numberofmarkers' => 2,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        $manager = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $marker1 = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $marker2 = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        // Each entry is [submission finalised?, [stage => feedback finalised?]].
        $cases = [
            'no marks' => [1, []],
            'one of two marks' => [1, ['assessor_1' => 1]],
            'both marks' => [1, ['assessor_1' => 1, 'assessor_2' => 1]],
            'one mark still draft' => [1, ['assessor_1' => 1, 'assessor_2' => 0]],
            'not submitted yet' => [0, []],
        ];
        $markers = ['assessor_1' => $marker1, 'assessor_2' => $marker2];
        foreach ($cases as [$finalised, $feedbacks]) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $submission = $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => $finalised,
            ], $coursework);
            foreach ($feedbacks as $stage => $feedbackfinalised) {
                $generator->create_feedback([
                    'submissionid' => $submission->id,
                    'assessorid' => $markers[$stage]->id,
                    'stageidentifier' => $stage,
                    'grade' => 50,
                    'finalised' => $feedbackfinalised,
                ]);
            }
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Only the finalised submissions missing at least one finalised mark are counted, each only once.
        $messages = $this->get_messages_by_recipient($sink->get_messages());
        $body = $this->normalise_body($messages[$manager->email]->body);
        $this->assertStringContainsString('3 submissions awaiting marking and agreement', $body);
    }

    public function test_reminders_task_does_not_include_marker_breakdown_for_managers_without_allocation(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 0,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $manager = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $this->get_messages_by_recipient($sink->get_messages());
        $this->assertCount(2, $messages);
        $body = $this->normalise_body($messages[$manager->email]->body);
        $this->assertStringContainsString('1 submissions awaiting marking and agreement', $body);
        $this->assertStringNotContainsString('Marker:', $body);
    }

    public function test_reminders_task_sends_agreed_marking_reminders_to_managers_for_all_submissions(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('+5 days noon'),
        ]);

        // A manager who is also allocated to one of the submissions, and one who isn't allocated at all.
        $managerallocated = $this->getDataGenerator()->create_and_enrol(
            $course,
            'manager',
            ['firstname' => 'Steve', 'lastname' => 'Smith']
        );
        $managerunallocated = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $students = [
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
            $this->getDataGenerator()->create_and_enrol($course, 'student'),
        ];

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        foreach ($students as $student) {
            $generator->create_submission([
                'courseworkid' => $coursework->id,
                'allocatableid' => $student->id,
                'allocatabletype' => 'user',
                'finalisedstatus' => 1,
            ], $coursework);
        }
        $generator->create_allocation([
            'courseworkid' => $coursework->id,
            'allocatableid' => $students[0]->id,
            'allocatabletype' => 'user',
            'assessorid' => $managerallocated->id,
            'stageidentifier' => 'assessor_1',
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Both managers get a single email covering all 3 submissions, not just the allocated one, with a breakdown
        // of the allocated agreed marking outstanding per marker. The unallocated manager has none, so isn't listed.
        $messages = $this->get_messages_by_recipient($sink->get_messages());
        $this->assertCount(2, $messages);
        foreach ([$managerallocated, $managerunallocated] as $manager) {
            $body = $this->normalise_body($messages[$manager->email]->body);
            $this->assertStringContainsString('Agreed marking due in 5 days', $body);
            $this->assertStringContainsString('3 submission(s) awaiting agreed final marking', $body);
            $this->assertStringNotContainsString('1 submission(s) awaiting agreed final marking', $body);
            $this->assertMatchesRegularExpression('/Marker:.*Steve Smith \(.*?\): 1 submission\b/', $body);
            $this->assertStringNotContainsString(fullname($managerunallocated), $body);
        }
    }

    public function test_reminders_task_sends_reminders_to_users_with_manager_capability_in_course(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'initialmarkingdeadline' => strtotime('today noon'),
        ]);

        // A role which can only moderate, assigned at course level, and with no marking capabilities.
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'courseworkmanager']);
        assign_capability('mod/coursework:administergrades', CAP_ALLOW, $roleid, \context_course::instance($course->id));
        assign_capability('mod/coursework:receivemanagermarkingreminders', CAP_ALLOW, $roleid, \context_course::instance($course->id));
        $manager = $this->getDataGenerator()->create_and_enrol($course, 'student');
        role_assign($roleid, $manager->id, \context_course::instance($course->id));

        // A teacher who isn't allocated to anything, so shouldn't be reminded.
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($manager->email, $messages[0]->to);
        $body = $this->normalise_body($messages[0]->body);
        $this->assertStringContainsString('1 submissions awaiting marking and agreement', $body);
    }

    /**
     * A marker without the receivemarkingreminders capability should never be reminded, even though they can mark, have
     * outstanding marking, and there are initial and agreed deadlines in every reminder period.
     *
     * @dataProvider allocation_enabled_provider
     * @param int $allocationenabled
     */
    public function test_reminders_task_does_not_send_reminders_to_markers_without_capability(int $allocationenabled): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        // Let teachers do agreed marking as well, so that both markers qualify for every type of reminder.
        $teacherrole = $this->get_role_id('editingteacher');
        assign_capability('mod/coursework:addinitialgrade', CAP_ALLOW, $teacherrole, $coursecontext);
        assign_capability('mod/coursework:addagreedgrade', CAP_ALLOW, $teacherrole, $coursecontext);
        assign_capability('mod/coursework:addallocatedagreedgrade', CAP_ALLOW, $teacherrole, $coursecontext);

        // The two markers are identical, except that one is prohibited from receiving reminders.
        $marker = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $markerwithoutcapability = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $roleid = $this->getDataGenerator()->create_role(['shortname' => 'noreminders']);
        assign_capability('mod/coursework:receivemarkingreminders', CAP_PROHIBIT, $roleid, $coursecontext);
        role_assign($roleid, $markerwithoutcapability->id, $coursecontext);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');

        // Create an activity with an outstanding submission for each type of deadline, in each reminder period.
        foreach (['initialmarkingdeadline', 'agreedgrademarkingdeadline'] as $deadlinefield) {
            foreach (['today noon', '+5 days noon'] as $due) {
                $coursework = $this->getDataGenerator()->create_module('coursework', [
                    'course' => $course->id,
                    'allocationenabled' => $allocationenabled,
                    'numberofmarkers' => 2,
                    $deadlinefield => strtotime($due),
                ]);
                $generator->create_submission([
                    'courseworkid' => $coursework->id,
                    'allocatableid' => $student->id,
                    'allocatabletype' => 'user',
                    'finalisedstatus' => 1,
                ], $coursework);

                if ($allocationenabled) {
                    foreach (['assessor_1' => $marker, 'assessor_2' => $markerwithoutcapability] as $stage => $assessor) {
                        $generator->create_allocation([
                            'courseworkid' => $coursework->id,
                            'allocatableid' => $student->id,
                            'allocatabletype' => 'user',
                            'assessorid' => $assessor->id,
                            'stageidentifier' => $stage,
                        ]);
                    }
                }
            }
        }

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        // Only the marker with the capability is reminded, which also proves there was something to remind them about.
        $this->assertEquals(
            [$marker->email],
            array_map(fn($message) => $message->to, $sink->get_messages())
        );
    }

    /**
     * Data provider for tests which should behave the same with and without marker allocation.
     * @return array
     */
    public static function allocation_enabled_provider(): array {
        return [
            'Allocation enabled' => [1],
            'Allocation disabled' => [0],
        ];
    }

    public function test_reminders_task_does_not_remind_managers_when_everything_is_marked(): void {
        $this->setAdminUser();
        $this->assign_reminder_capabilities();

        $course = $this->getDataGenerator()->create_course();
        $coursework = $this->getDataGenerator()->create_module('coursework', [
            'course' => $course->id,
            'allocationenabled' => 1,
            'numberofmarkers' => 2,
            'agreedgrademarkingdeadline' => strtotime('today noon'),
        ]);

        $manager = $this->getDataGenerator()->create_and_enrol($course, 'manager');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $submission = $generator->create_submission([
            'courseworkid' => $coursework->id,
            'allocatableid' => $student->id,
            'allocatabletype' => 'user',
            'finalisedstatus' => 1,
        ], $coursework);
        $generator->create_feedback([
            'submissionid' => $submission->id,
            'assessorid' => $manager->id,
            'stageidentifier' => 'final_agreed_1',
            'grade' => 50,
            'finalised' => 1,
        ]);

        $sink = $this->redirectEmails();
        $task = new reminders_task();
        $task->execute();
        $this->runAdhocTasks(mail_task::class);

        $this->assertCount(0, $sink->get_messages());
    }

    /**
     * Allow the standard marking roles to receive reminders, as no roles have these capabilities by default.
     */
    private function assign_reminder_capabilities(): void {
        $context = \context_system::instance();
        foreach (['teacher', 'editingteacher', 'manager'] as $shortname) {
            assign_capability(reminders_task::MARKER_CAPABILITY, CAP_ALLOW, $this->get_role_id($shortname), $context);
        }
        assign_capability(reminders_task::MANAGER_CAPABILITY, CAP_ALLOW, $this->get_role_id('manager'), $context);
    }

    /**
     * Get the id of a role from its shortname.
     * @param string $shortname
     * @return int
     */
    private function get_role_id(string $shortname): int {
        global $DB;
        return (int)$DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
    }

    /**
     * Key captured emails by their recipient's email address.
     * @param array $messages
     * @return array
     */
    private function get_messages_by_recipient(array $messages): array {
        $return = [];
        foreach ($messages as $message) {
            $return[$message->to] = $message;
        }
        return $return;
    }

    /**
     * Collapse an email body down to a single line, so line wrapping and quoted-printable encoding
     * don't break string assertions.
     * @param string $body
     * @return string
     */
    private function normalise_body(string $body): string {
        $body = quoted_printable_decode($body);
        return preg_replace('/\s+/', ' ', $body);
    }
}
