@mod @mod_coursework
Feature: Auto releasing the student feedback without cron

  As a student
  I want to be able to see my grades and feedback as soon as the deadline
  for automatic release passes
  So that I get the feedback I need and don't think the system is broken

  Background:
    Given the following "course" exists:
      | fullname  | Course 1 |
      | shortname | C1       |
    And the following "activities" exist:
      | activity   | course | name          | numberofmarkers | deadline    | individualfeedback |
      | coursework | C1     | Future        | 1               | ##-2 week## | ##+1 week##        |
      | coursework | C1     | Passed        | 1               | ##-2 week## | ##-1 week##        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | student   | student1 | student1@example.com |
      | teacher1 | teacher   | teacher1 | teacher1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | teacher1 | C1     | teacher |
      | student1 | C1     | student |
    And the following "mod_coursework > submissions" exist:
      | allocatable | coursework | finalisedstatus |
      | student1    | Future     | 1               |
      | student1    | Passed     | 1               |
    And the following "mod_coursework > feedbacks" exist:
      | allocatable | coursework | assessor | stageidentifier | grade | feedbackcomment | finalised |
      | student1    | Future     | teacher1 | assessor_1      | 58    | Blah            | 1         |
      | student1    | Passed     | teacher1 | assessor_1      | 58    | Blah            | 1         |

  Scenario: auto release does not happen before the deadline without the cron running
    When I am on the "Future" "coursework activity" page logged in as "student1"
    Then I should not see "Released"

  Scenario: auto release happens after the deadline without the cron running
    When I am on the "Passed" "coursework activity" page logged in as "student1"
    Then I should see "Released"
