@mod @mod_coursework
Feature: Visibility of group members for teachers, with and without blind marking

  As a manager
  I want to be able to prevent teachers from seeing each others' marks
  So that I can be sure that they are not influenced by each other and the marking is fair

  Background:
    Given the following "course" exists:
      | fullname  | Course 1 |
      | shortname | C1       |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | teacher   | teacher1 | teacher1@example.com |
      | student1 | student   | student1 | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | teacher1 | C1     | teacher |
      | student1 | C1     | student |
    And the following "groups" exist:
      | course | idnumber | name     |
      | C1     | G1       | My group |
    And the following "group members" exist:
      | group | user     |
      | G1    | student1 |
    And the following "groupings" exist:
      | name | course | idnumber |
      | GX1  | C1     | GXI1     |
    And the following "grouping groups" exist:
      | grouping | group |
      | GXI1     | G1    |

  @javascript
  Scenario Outline: The user names in the group cells are <visibility> from teachers <withblind> blind marking
    Given the following "activity" exists:
      | activity     | coursework     |
      | course       | C1             |
      | name         | Coursework     |
      | blindmarking | <blindmarking> |
      | renamefiles  | <blindmarking> |
      | usegroups    | 1              |
    And I am on the "Coursework" "coursework activity" page logged in as "teacher1"
    Then I should see "View members" in the "My group" "table_row"
    And I click on "View members" "button"
    Then I should see "<shown>" in the ".dropdown-menu.show" "css_element"
    And I should not see "<notshown>" in the ".dropdown-menu.show" "css_element"

    Examples:
      | visibility | withblind | blindmarking | shown              | notshown           |
      | visible    | without   | 0            | student student1   | Members are hidden |
      | hidden     | with      | 1            | Members are hidden | student student1   |
