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
 * Tests for the PDF annotations handled by the mod_coursework privacy provider.
 *
 * @package    mod_coursework
 * @copyright  2026 UCL
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursework;

use context_module;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_coursework\models\coursework;
use mod_coursework\privacy\provider;

/**
 * Tests for the PDF annotations handled by the mod_coursework privacy provider.
 *
 * @covers \mod_coursework\privacy\provider
 */
final class provider_test extends provider_testcase {
    /** @var context_module The coursework context. */
    private context_module $context;

    /** @var \stdClass The student who submitted. */
    private \stdClass $student;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        if (!class_exists(\local_pdfjs\privacy\provider::class)) {
            $this->markTestSkipped('local_pdfjs is not installed');
        }

        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_coursework');
        $instance = $generator->create_instance(['course' => $course->id, 'grade' => 100]);
        $this->context = context_module::instance(get_coursemodule_from_instance('coursework', $instance->id)->id);
        $submission = $generator->create_submission(
            (object)[
                'courseworkid' => $instance->id,
                'allocatableid' => $this->student->id,
                'allocatabletype' => 'user',
                'authorid' => $this->student->id,
            ],
            coursework::get_from_id($instance->id)
        );
        $feedback = $generator->create_feedback((object)[
            'submissionid' => $submission->id,
            'assessorid' => $teacher->id,
            'stageidentifier' => 'assessor_1',
        ]);

        $this->create_annotation($feedback->id, 'essay.pdf');
        // Annotations from before they were stored against feedbacks.
        $this->create_annotation($submission->id + 1000, 'unlinked.pdf');
    }

    public function test_export_includes_annotations_with_feedback(): void {
        $this->export_context_data_for_user($this->student->id, $this->context, 'mod_coursework');

        $files = writer::with_context($this->context)->get_files([
            get_string('privacy:pdfannotationspath', 'mod_coursework'),
            'assessor_1',
        ]);
        $this->assertEquals(['essay.pdf'], array_keys($files));
    }

    public function test_delete_data_for_user_deletes_annotations_with_feedback(): void {
        provider::delete_data_for_user(
            new approved_contextlist($this->student, 'mod_coursework', [$this->context->id])
        );

        $this->assertEquals(['unlinked.pdf'], $this->annotation_filenames());
    }

    public function test_delete_data_for_all_users_in_context_deletes_all_annotations(): void {
        provider::delete_data_for_all_users_in_context($this->context);

        $this->assertEmpty($this->annotation_filenames());
    }

    /**
     * Store an annotated PDF against an item.
     *
     * @param int $itemid The item the annotations belong to.
     * @param string $filename The file name.
     */
    private function create_annotation(int $itemid, string $filename): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'local_pdfjs',
            'filearea' => 'pdfannotations',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], 'annotated');
    }

    /**
     * Names of the annotated files left in the coursework.
     *
     * @return string[]
     */
    private function annotation_filenames(): array {
        $files = get_file_storage()->get_area_files($this->context->id, 'local_pdfjs', 'pdfannotations', false, 'filename', false);

        return array_values(array_map(fn($file) => $file->get_filename(), $files));
    }
}
