@local @local_shula
Feature: Turn Shula AI off for one course
  In order to keep Shula AI out of one course
  As an editing teacher
  I need a Shula AI setting in the course settings, which a disabled category overrides

  Background:
    Given the following "categories" exist:
      | name | category | idnumber |
      | On   | 0        | ON       |
      | Off  | 0        | OFF      |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | ON       |
      | Course 2 | C2        | OFF      |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher1 | C2     | editingteacher |
    And the Shula AI setting of category "ON" is "enabled"
    And the Shula AI setting of category "OFF" is "disabled"

  @javascript
  Scenario: An editing teacher turns Shula AI off for a course and on again
    Given I am on the "C1" "Course editing" page logged in as "teacher1"
    And I expand all fieldsets
    When I set the field "Turn off Shula AI for this course" to "1"
    And I press "Save and display"
    And I am on the "C1" "Course editing" page
    And I expand all fieldsets
    Then the field "Turn off Shula AI for this course" matches value "1"
    And I set the field "Turn off Shula AI for this course" to "0"
    And I press "Save and display"
    And I am on the "C1" "Course editing" page
    And I expand all fieldsets
    And the field "Turn off Shula AI for this course" matches value "0"
    And I log in as "admin"
    And I navigate to "Reports > Logs" in site administration
    And I press "Get these logs"
    And I should see "Shula AI course setting updated"
    And I should see "Shula AI disabled for a course"

  Scenario: Under a disabled category the setting is read-only and says why
    When I am on the "C2" "Course editing" page logged in as "teacher1"
    And I expand all fieldsets
    Then I should see "Shula AI is turned off for the category this course is in. Contact your administrator."
    And the "Turn off Shula AI for this course" "field" should be disabled
