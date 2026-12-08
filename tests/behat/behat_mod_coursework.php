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
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

use Behat\Gherkin\Node\TableNode;
use Moodle\BehatExtension\Exception\SkippedException;

/**
 * Custom behat steps for mod_coursework
 * Please use sparingly!
 */
class behat_mod_coursework extends behat_base {
    /**
     * Turnitin has been configured for behat
     *
     * @Given Turnitin has been configured for behat
     * @throws \Moodle\BehatExtension\Exception\SkippedException
     */
    public function turnitin_has_been_configured_for_behat() {
        if (
            empty(getenv('TII_APIBASEURL'))
            || empty(getenv('TII_ACCOUNT'))
            || empty(getenv('TII_SECRET'))
        ) {
            throw new SkippedException("TII not configured for behat.
                Easiest approach is to add the following to config.php:
                putenv('TII_ACCOUNT=XXXXXXXXXX');
                putenv('TII_SECRET=XXXXXXXXXX');
                putenv('TII_APIBASEURL=https://api.turnitinuk.com');
            ");
        }
    }

    /**
     * Make a rubric the active grading method for a coursework, without going through the UI.
     *
     * The table has the same format as the core "I define the following rubric:" step: one row per criterion,
     * holding the criterion description followed by pairs of level definition and points.
     *
     * @Given /^the coursework "(?P<name_string>(?:[^"]|\\")*)" uses the following rubric:$/
     * @param string $name coursework name.
     * @param TableNode $table criteria and levels.
     */
    public function the_coursework_uses_the_following_rubric(string $name, TableNode $table) {
        $criteria = [];
        foreach ($table->getRows() as $row) {
            $description = array_shift($row);
            $levels = [];
            foreach (array_chunk($row, 2) as $level) {
                if (count($level) === 2 && trim($level[0]) !== '') {
                    $levels[$level[0]] = (float)$level[1];
                }
            }
            $criteria[$description] = $levels;
        }

        $this->create_grading_definition('gradingform_rubric', $name, function ($generator, $context) use ($criteria) {
            return $generator->create_instance($context, 'mod_coursework', 'submissions', 'Test rubric', '', $criteria);
        });
    }

    /**
     * Make a marking guide the active grading method for a coursework, without going through the UI.
     *
     * The table has the same format as the core "I define the following marking guide:" step.
     *
     * @Given /^the coursework "(?P<name_string>(?:[^"]|\\")*)" uses the following marking guide:$/
     * @param string $name coursework name.
     * @param TableNode $table criteria with the columns "Criterion name", "Description for students",
     *     "Description for markers" and "Maximum score".
     */
    public function the_coursework_uses_the_following_marking_guide(string $name, TableNode $table) {
        $criteria = [];
        foreach ($table->getHash() as $row) {
            $criteria[$row['Criterion name']] = [
                'description' => $row['Description for students'],
                'descriptionmarkers' => $row['Description for markers'],
                'maxscore' => (float)$row['Maximum score'],
            ];
        }

        $this->create_grading_definition('gradingform_guide', $name, function ($generator, $context) use ($criteria) {
            return $generator->create_instance($context, 'mod_coursework', 'submissions', 'Test marking guide', '', $criteria);
        });
    }

    /**
     * Add frequently used comments to the marking guide of a coursework.
     *
     * @Given /^the coursework "(?P<name_string>(?:[^"]|\\")*)" marking guide has the following frequently used comments:$/
     * @param string $name coursework name.
     * @param TableNode $table one comment per row.
     */
    public function the_coursework_marking_guide_has_the_following_frequently_used_comments(string $name, TableNode $table) {
        $comments = [];
        foreach ($table->getColumn(0) as $index => $comment) {
            $comments["NEWID{$index}"] = ['sortorder' => $index, 'description' => $comment];
        }

        $this->create_grading_definition('gradingform_guide', $name, function ($generator, $context) use ($comments) {
            $controller = get_grading_manager($context, 'mod_coursework', 'submissions')->get_controller('guide');
            $definition = $controller->get_definition_for_editing();
            $definition->guide['comments'] = $comments;
            $definition->status = gradingform_controller::DEFINITION_STATUS_READY;
            $controller->update_definition($definition);
            return $controller;
        });
    }

    /**
     * Run a grading form generator against a coursework, as admin because the generators record the user.
     *
     * @param string $component the grading form plugin, for example gradingform_rubric.
     * @param string $name coursework name.
     * @param callable $callback given the plugin generator and module context.
     */
    protected function create_grading_definition(string $component, string $name, callable $callback) {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/grade/grading/lib.php');

        $context = context_module::instance($this->get_cm_by_coursework_name($name)->id);
        $generator = testing_util::get_data_generator()->get_plugin_generator($component);

        $previoususer = $USER;
        \core\session\manager::set_user(get_admin());
        try {
            $callback($generator, $context);
        } finally {
            \core\session\manager::set_user($previoususer);
        }
    }

    /**
     * Check whether a rubric level is selected in a rubric that is being filled in.
     *
     * The core "the level with ... points is not selected for the rubric criterion" step only works when viewing a
     * graded rubric, as on the grading form an unselected radio has no checked attribute, so its XPath never matches.
     *
     * @Then /^the rubric level with "(?P<points_number>\d+)" points (?P<isnot>is|is not) checked for criterion "(?P<criterion_string>(?:[^"]|\\")*)"$/
     * @param int $points
     * @param string $isnot "is" or "is not".
     * @param string $criterionname
     * @throws \Behat\Mink\Exception\ExpectationException
     */
    public function the_rubric_level_is_checked_for_criterion(int $points, string $isnot, string $criterionname) {
        $criterion = behat_context_helper::escape($criterionname);
        $xpath = "//tr[contains(concat(' ', normalize-space(@class), ' '), ' criterion ')]" .
            "[./td[contains(concat(' ', normalize-space(@class), ' '), ' description ')][normalize-space(text())=$criterion]]" .
            "//td[contains(concat(' ', normalize-space(@class), ' '), ' level ')]" .
            "[.//span[@class='scorevalue'][normalize-space(text())='$points']]";

        $level = $this->find('xpath', $xpath);
        $radio = $level->find('css', 'input[type="radio"]');

        $checked = $level->hasClass('checked') && $radio && $radio->isChecked();
        $expected = ($isnot === 'is');

        if ($checked !== $expected) {
            throw new \Behat\Mink\Exception\ExpectationException(
                "The \"$points\" points level for criterion \"$criterionname\" " . ($checked ? 'is' : 'is not') . ' checked',
                $this->getSession()
            );
        }
    }

    /**
     * Checks a field found by xpath matches a multiline value.
     *
     * Core only provides a multiline match for fields found by label, which does not work for fields that only
     * have an aria-label, such as rubric remarks.
     *
     * @Then /^the field with xpath "(?P<xpath_string>(?:[^"]|\\")*)" matches multiline:$/
     * @param string $xpath
     * @param \Behat\Gherkin\Node\PyStringNode $value
     */
    public function the_field_with_xpath_matches_multiline(string $xpath, \Behat\Gherkin\Node\PyStringNode $value): void {
        $this->execute('behat_forms::the_field_with_xpath_matches_value', [$xpath, (string)$value]);
    }

    /**
     * Creates a ready ranged rubric (gradingform_rubric_ranges) for the submissions of a coursework.
     *
     * The levels column is a comma separated list of "definition:score" pairs, and ranged is 1 or 0.
     *
     * @Given /^the "(?P<coursework>(?:[^"]|\\")*)" coursework uses the following ranged rubric:$/
     * @param string $courseworkname The coursework name.
     * @param \Behat\Gherkin\Node\TableNode $table The criteria.
     * @throws SkippedException if the ranged rubric plugin is not installed.
     */
    public function the_coursework_uses_the_following_ranged_rubric(
        string $courseworkname,
        \Behat\Gherkin\Node\TableNode $table
    ): void {
        if (!core_component::get_component_directory('gradingform_rubric_ranges')) {
            throw new SkippedException('The gradingform_rubric_ranges plugin is not installed.');
        }

        $criteria = [];
        foreach ($table->getHash() as $row) {
            $levels = [];
            foreach (explode(',', $row['levels']) as $level) {
                [$definition, $score] = array_map('trim', explode(':', $level));
                $levels[$definition] = (float)$score;
            }
            $criteria[] = [
                'name' => $row['criterion'],
                'isranged' => (int)$row['ranged'],
                'levels' => $levels,
            ];
        }

        $cm = $this->get_cm_by_coursework_name($courseworkname);
        self::set_user();
        $generator = testing_util::get_data_generator()->get_plugin_generator('gradingform_rubric_ranges');
        $generator->create_instance(
            context_module::instance($cm->id),
            'mod_coursework',
            'submissions',
            $courseworkname . ' ranged rubric',
            'Ranged rubric',
            $criteria,
        );
    }

    /**
     * Convert page names to URLs for steps like 'When I am on the "[identifier]" "[page type]" page'.
     *
     * Recognised page names are:
     * | pagetype             | name meaning    | description                                |
     * | Download final marks | Coursework name | The export final marks CSV link (view.php) |
     *
     * @param string $type identifies which type of page this is, for example, "Download final marks".
     * @param string $identifier identifies the Coursework instance, for example, the instance's name.
     * @return moodle_url the corresponding URL.
     * @throws Exception with a meaningful error message if the specified page cannot be found.
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'download final marks':
                return new moodle_url('/mod/coursework/view.php', [
                    'id' => $this->get_cm_by_coursework_name($identifier)->id,
                    'export' => '1',
                ]);

            default:
                throw new Exception("Unrecognised coursework page type '$type'.");
        }
    }

    /**
     * Get a coursework cmid from the coursework name.
     *
     * @param string $name coursework name.
     * @return stdClass cm from get_coursemodule_from_instance.
     */
    protected function get_cm_by_coursework_name(string $name): stdClass {
        $coursework = $this->get_coursework_by_name($name);
        return get_coursemodule_from_instance('coursework', $coursework->id, $coursework->course);
    }

    /**
     * Get a coursework by name.
     *
     * @param string $name coursework name.
     * @return stdClass the corresponding DB row.
     */
    protected function get_coursework_by_name(string $name): stdClass {
        global $DB;
        return $DB->get_record('coursework', ['name' => $name], '*', MUST_EXIST);
    }
}
