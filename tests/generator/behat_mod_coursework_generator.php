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
 * @package mod_coursework
 * @author Andrew Hancox <andrewdchancox@googlemail.com>
 * @author Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @link https://opensourcelearning.co.uk
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright  2026 onwards UCL <andrewdchancox@googlemail.com>
 */

use core\exception\coding_exception;
use mod_coursework\models\coursework;

/**
 * @package mod_coursework
 * @author Andrew Hancox <andrewdchancox@googlemail.com>
 * @author Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @link https://opensourcelearning.co.uk
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright  2026 onwards UCL <andrewdchancox@googlemail.com>
 */
class behat_mod_coursework_generator extends behat_generator_base {
    /**
     * Get a list of the entities that Behat can create using the generator step.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'submissions' => [
                'singular' => 'submission',
                'datagenerator' => 'submission',
                'required' => ['allocatable', 'coursework'],
                'switchids' => [
                    'allocatable' => 'allocatableid',
                    'coursework' => 'courseworkid',
                    'createdby' => 'createdby',
                ],
            ],
            'feedbacks' => [
                'singular' => 'feedback',
                'datagenerator' => 'feedback',
                'required' => ['allocatable', 'coursework', 'assessor'],
                'switchids' => [
                    'allocatable' => 'allocatableid',
                    'coursework' => 'courseworkid',
                    'assessor' => 'assessorid',
                ],
            ],
            'allocations' => [
                'singular' => 'allocation',
                'datagenerator' => 'allocation',
                'required' => ['allocatable', 'coursework', 'assessor', 'stageidentifier'],
                'switchids' => [
                    'allocatable' => 'allocatableid',
                    'coursework' => 'courseworkid',
                    'assessor' => 'assessorid',
                ],
            ],
            'deadline_extensions' => [
                'singular' => 'deadline_extension',
                'datagenerator' => 'deadline_extension',
                'required' => ['allocatable', 'coursework', 'deadline'],
                'switchids' => [
                    'allocatable' => 'allocatableid',
                    'coursework' => 'courseworkid',
                ],
            ],
            'personaldeadlines' => [
                'singular' => 'personaldeadline',
                'datagenerator' => 'personaldeadline',
                'required' => ['allocatable', 'coursework', 'deadline'],
                'switchids' => [
                    'allocatable' => 'allocatableid',
                    'coursework' => 'courseworkid',
                ],
            ],
        ];
    }

    /**
     * Turn the advancedgrading column of a feedback into criterion values for the data generator.
     *
     * The column lists one criterion per line or per ';', each as 'criterion: score: remark'
     * (the remark is optional), for example 'G1: 2: Good work; G2: 8'.
     *
     * @param array $data
     * @return array
     */
    protected function preprocess_feedback(array $data): array {
        if (!isset($data['advancedgrading'])) {
            return $data;
        }

        $values = [];
        foreach (preg_split('/\s*[;\n]\s*/', trim($data['advancedgrading'])) as $item) {
            if ($item === '') {
                continue;
            }
            $parts = array_map('trim', explode(':', $item, 3));
            if (count($parts) < 2) {
                throw new coding_exception("Advanced grading value '$item' should be 'criterion: score: remark'");
            }
            $values[$parts[0]] = ['score' => $parts[1], 'remark' => $parts[2] ?? ''];
        }
        $data['advancedgrading'] = $values;

        return $data;
    }

    protected function get_createdby_id(string $createdby): int {
        if ($user = \core_user::get_user_by_username($createdby)) {
            return $user->id;
        }
        throw new coding_exception('Unable to resolve createdby.');
    }

    protected function get_assessor_id(string $assessor): int {
        if ($user = \core_user::get_user_by_username($assessor)) {
            return $user->id;
        }
        throw new coding_exception('Unable to resolve assessor.');
    }

    protected function get_allocatable_id(string $allocatable): int {
        global $DB;

        if ($user = \core_user::get_user_by_username($allocatable)) {
            return $user->id;
        }

        if ($group = $DB->get_field('groups', 'id', ['idnumber' => $allocatable])) {
            return $group;
        }

        throw new coding_exception('Unable to resolve allocatable.');
    }

    protected function get_coursework_id(string $coursework): int {
        if ($courseworkobj = coursework::find(['name' => $coursework])) {
            $id = $courseworkobj->id();
        }

        if (empty($id)) {
            throw new coding_exception('Unable to resolve coursework.');
        }

        return $id;
    }
}
