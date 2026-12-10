@local @local_shula
Feature: Course changes in a Shula course never block the teacher
  In order to edit a course that uses Shula without waiting on Shula
  As a teacher
  My changes are saved at once, and the Shula updates run later as background tasks

  Background:
    Given the following "courses" exist:
      | fullname | shortname | numsections |
      | Course 1 | C1        | 1           |
    And the following "activities" exist:
      | activity | name        | course | idnumber | toolurl                             |
      | lti      | Shula tutor | C1     | shula1   | https://shula-ai.com/lti/launch     |
      | page     | Page 1      | C1     | page1    |                                     |
    And the following config values are set as admin:
      | config                 | value                                         | plugin      |
      | shula_institution_id   | inst-behat                                    | local_shula |
      | shula_lti_identifier   | shula-ai.com                                  | local_shula |
      | shula_webhook_endpoint | https://shula.invalid/api/v1/webhook/moodle/  | local_shula |

  Scenario: Editing an activity saves at once and its update runs as a task
    Given I am on the "Page 1" "page activity editing" page logged in as "admin"
    When I set the field "Name" to "Page 1 renamed"
    And I press "Save and return to course"
    Then I should see "Page 1 renamed"
    # Without a webhook secret the tasks send nothing, and complete.
    And I run all adhoc tasks
    And I should see "Page 1 renamed"

  Scenario: Editing course settings saves at once
    Given I am on the "C1" "course editing" page logged in as "admin"
    When I set the field "Course full name" to "Course 1 renamed"
    And I press "Save and display"
    Then I should see "Course 1 renamed"
    And I run all adhoc tasks
