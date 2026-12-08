@mod @mod_coursework @mod_coursework_file_renaming
Feature: File renaming for submission files
  As a teacher
  I want submitted files to be renamed with anonymous identifiers
  So that I can ensure blind marking integrity and student anonymity

  Background:
    Given the following "course" exists:
      | fullname  | Course 1 |
      | shortname | C1       |
    And the following "users" exist:
      | username | firstname | lastname | email                | idnumber |
      | student1 | student   | student1 | student1@example.com | TEST001  |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following config values are set as admin:
      | candidate_provider | idnumber | mod_coursework |

  @javascript @_file_upload
  Scenario: Multiple files from same student get sequential numbers
    Given the following "activity" exists:
      | activity    | coursework |
      | course      | C1         |
      | name        | Coursework |
      | maxfiles    | 2          |
      | renamefiles | 1          |
    And I am on the "Coursework" "coursework activity" page logged in as "student1"
    And I click on "Upload your submission" "link"
    And I upload "mod/coursework/tests/files_for_uploading/Test_document.docx" file to "Upload a file" filemanager
    And I upload "mod/coursework/tests/files_for_uploading/Test_document_two.docx" file to "Upload a file" filemanager
    And I press "Submit"
    Then I should see "_1.docx"
    And I should see "_2.docx"
    And I should not see "Test_document.docx"
    And I should not see "Test_document_two.docx"

  @javascript @_file_upload
  Scenario Outline: Files are named from the <naming>, which cannot be changed once students have submitted
    Given the following "activity" exists:
      | activity     | coursework     |
      | course       | C1             |
      | name         | Coursework     |
      | maxfiles     | 2              |
      | blindmarking | <blindmarking> |
      | renamefiles  | 1              |
      | usecandidate | <usecandidate> |
    And I am on the "Coursework" "coursework activity" page logged in as "student1"
    And I click on "Upload your submission" "link"
    And I upload "mod/coursework/tests/files_for_uploading/Test_document.docx" file to "Upload a file" filemanager
    And I upload "mod/coursework/tests/files_for_uploading/Test_document_two.docx" file to "Upload a file" filemanager
    And I press "Submit"
    Then I should see "<prefix>_1.docx"
    And I should see "<prefix>_2.docx"
    And I should not see "Test_document.docx"
    And I should not see "Test_document_two.docx"
    And I should not see "<notprefix>_1.docx"
    When I am on the "Coursework" "coursework activity" page logged in as admin
    And I click on "Settings" "link"
    And I expand all fieldsets
    And I should see "<setting>"
    Then I should see "This setting cannot be changed because students have already submitted files."

    Examples:
      | naming                                        | blindmarking | usecandidate | prefix  | notprefix | setting                                  |
      | candidate number                              | 0            | 1            | TEST001 | Test      | Candidate number file naming is enabled. |
      | candidate number with blind marking           | 1            | 1            | TEST001 | Test      | Candidate number file naming is enabled. |
      | username hash when candidate number is off    | 1            | 0            |         | TEST001   | User ID hash file naming is enabled.     |
