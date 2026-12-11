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
 * Tests for the web service that gets a row of the grading table.
 *
 * @package   mod_coursework
 * @copyright 2026 Andrew Hancox at Open Source Learning <andrewdchancox@googlemail.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_coursework;

use advanced_testcase;
use mod_coursework\external\get_grading_table_row_data;
use require_login_exception;

/**
 * Tests for the web service that gets a row of the grading table.
 *
 * @covers \mod_coursework\external\get_grading_table_row_data
 */
final class get_grading_table_row_data_test extends advanced_testcase {
    use test_helpers\factory_mixin;

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A teacher on the course can get a row.
     */
    public function test_execute(): void {
        $coursework = $this->create_a_coursework();
        $student = $this->create_a_student();
        $manager = $this->getDataGenerator()->create_user();
        $this->enrol_as_manager($manager);
        $this->setUser($manager);

        $result = get_grading_table_row_data::execute($coursework->id, $student->id, 'user');
        $this->assertTrue($result['success']);
    }

    /**
     * People who cannot access the course cannot get a row.
     */
    public function test_execute_requires_course_access(): void {
        $coursework = $this->create_a_coursework();
        $student = $this->create_a_student();
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException(require_login_exception::class);
        get_grading_table_row_data::execute($coursework->id, $student->id, 'user');
    }
}
