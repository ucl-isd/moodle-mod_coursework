@mod @mod_coursework @mod_coursework_submission_unfinalise
Feature: Manager manually un-finalising a student submission

  As a manager
  I want to be able to unfinalise a student's submission after the deadline has passed
  if the coursework allows late submissions
  to enable the student to resubmit a different document

  Background:
    Given the following "course" exists:
      | fullname  | Course 1 |
      | shortname | C1       |
    And the following "activity" exists:
      | activity             | coursework    |
      | course               | C1            |
      | name                 | Coursework    |
      | allowlatesubmissions | 1             |
      | deadline             | ##yesterday## |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | manager1 | manager   | manager1 | manager1@example.com |
      | teacher1 | teacher   | teacher1 | teacher1@example.com |
      | teacher2 | teacher   | teacher2 | teacher2@example.com |
      | student1 | student   | student1 | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | manager1 | C1     | manager |
      | teacher1 | C1     | teacher |
      | teacher2 | C1     | teacher |
      | student1 | C1     | student |
    And the following "mod_coursework > submissions" exist:
      | allocatable | coursework | finalisedstatus |
      | student1    | Coursework | 1               |

  Scenario: Student visits the coursework page and sees the submission is finalised and cannot edit
    Given I am on the "Coursework" "coursework activity" page logged in as "student1"
    And I should see "Submitted"
    # So far the submission has not been unfinalised so I cannot edit as student.
    And I should not see "Edit your submission"

  Scenario: Teacher *cannot unfinalise* when visits the coursework page and sees the submission is finalised when the deadline has passed.
    When I am on the "Coursework" "coursework activity" page logged in as "teacher1"
    # I am not able to see the actions button so cannot click "Unfinalise submission".
    And I should not see "Actions" in the table row containing "student student1"
    And I should not see "Unfinalise submission"

  @javascript
  Scenario: Manager *can unfinalise* when visits the page and sees the submission is finalised when the deadline has passed.
    When I am on the "Coursework" "coursework activity" page logged in as "manager1"
    # The submission is finalised at this point so the submission will not say "Draft".
    And I should not see "Draft" in the table row containing "student student1"
    And I click on "Actions" "button"
    And I click on "Unfinalise submission" "link"
    And I should see "Are you sure you want to unfinalise the submission for student student1?"
    And I click on "Yes" "button"
    # The submission is now unfinalised so will say "Draft".
    And I should see "Draft" in the table row containing "student student1"

    And I am on the "Coursework" "coursework activity" page logged in as "student1"
    And I should see "Submitted"
    # Now the submission has been unfinalised so I can edit as student.
    And I should see "Edit your submission"
    And I click on "Edit your submission" "link"
    And I click on "Submit" "button"
    # Now it is finalised again, so I can no longer edit it.
    And I should see "Submitted"
    And I should not see "Edit your submission"

    When I am on the "Coursework" "coursework activity" page logged in as "manager1"
    # The submission is now finalised again (by the student) so will not say "Draft".
    And I should not see "Draft" in the table row containing "student student1"

  Scenario: Manager *cannot unfinalise* when visits the page and sees the submission is finalised when the deadline has passed and activity does not allow late submissions.
    Given the following "activity" exists:
      | activity             | coursework    |
      | course               | C1            |
      | name                 | No late       |
      | allowlatesubmissions | 0             |
      | deadline             | ##yesterday## |
    And the following "mod_coursework > submissions" exist:
      | allocatable | coursework | finalisedstatus |
      | student1    | No late    | 1               |
    When I am on the "No late" "coursework activity" page logged in as "manager1"
    # The submission is finalised at this point (so the submission will not say "Draft").
    And I should not see "Draft" in the table row containing "student student1"
    # Because late submissions are not allowed, I cannot unfinalise.
    And I should not see "Actions" in the table row containing "student student1"
