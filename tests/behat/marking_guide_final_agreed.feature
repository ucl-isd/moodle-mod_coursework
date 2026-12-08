@mod @mod_coursework @mod_coursework_marking_guide_agreement
Feature: Marking guide
  Users can make use of the marking guide to submit grades for final approval.

  Background:
    Given the following "course" exists:
      | fullname  | Course 1 |
      | shortname | C1       |
    And the following "activity" exists:
      | activity        | coursework    |
      | course          | C1            |
      | name            | Coursework    |
      | numberofmarkers | 2             |
      | deadline        | ##yesterday## |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | teacher   | teacher1 | teacher1@example.com |
      | teacher2 | teacher   | teacher2 | teacher2@example.com |
      | student1 | student   | student1 | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | teacher1 | C1     | teacher |
      | teacher2 | C1     | teacher |
      | student1 | C1     | student |
    And the following "mod_coursework > submissions" exist:
      | allocatable | coursework | finalisedstatus |
      | student1    | Coursework | 1               |

    And the coursework "Coursework" uses the following marking guide:
      | Criterion name | Description for students | Description for markers | Maximum score |
      | A criteria     | Description for students | Description for markers | 100           |

    And the following "mod_coursework > feedbacks" exist:
      | allocatable | coursework | assessor | stageidentifier | advancedgrading                           |
      | student1    | Coursework | teacher1 | assessor_1      | A criteria: 6: Grader one likes it        |
      | student1    | Coursework | teacher2 | assessor_2      | A criteria: 8: Grader two really likes it |

  @javascript
  Scenario: Submit final stage as marking guide and verify required grade validation.
    Given I am on the "Coursework" "coursework activity" page logged in as "admin"
    And I follow "Agree marking"
    Then the field "A criteria criterion remark" matches value ""

    And I should see "A criteria"
    And I should see "6" in the "A criteria" "table_row"
    And I should see "8" in the "A criteria" "table_row"
    And I should see "Grader one likes it" in the "Feedback" "table_row"
    And I should see "Grader two really likes it" in the "Feedback" "table_row"
    When I set the field "Mark (0–100)" to ""
    And I press "Save and finalise"
    Then I should not see "Feedback saved"

    And I set the field "A criteria criterion remark" to "Final agreed feedback"
    And I set the field "Mark (0–100)" to "10"
    And I press "Save and finalise"
    Then I should see "Feedback saved" in the "student1" "table_row"
    And I should see "Ready for release" in the "student1" "table_row"
    And I should see "10" in the "[data-behat-markstage='final_agreed']" "css_element"

    And I follow "Release the marks"
    And I press "Confirm"

    When I am on the "Coursework" "coursework activity" page logged in as "student1"
    Then I should see "Final agreed feedback" in the ".coursework-feedback .behat-criterion-remark" "css_element"

  @javascript
  Scenario: Submit final stage as simple direct grading.
    Given I am on the "Coursework" "coursework activity" page logged in as "admin"
    And I navigate to "Settings" in current page administration
    And I set the field "finalstagegrading" to "1"
    And I press "Save and display"
    And I follow "Agree marking"
    And I should see "A criteria"
    And I set the field "Mark" to "10"
    And I press "Save and finalise"
    Then I should see "Ready for release" in the "student1" "table_row"
    And I should see "10" in the "[data-behat-markstage='final_agreed']" "css_element"
