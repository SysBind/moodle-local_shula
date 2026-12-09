@local @local_shula
Feature: Exclude one activity from Shula AI
  In order to keep one activity's material out of Shula AI
  As a teacher who manages activities
  I need a Shula AI setting on supported activities in courses where Shula AI is on

  Background:
    Given the following "categories" exist:
      | name | category | idnumber |
      | On   | 0        | ON       |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | ON       |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | page     | Notes   | C1     | PAGE1    |
      | choice   | Poll    | C1     | CHOICE1  |
    And the Shula AI setting of category "ON" is "enabled"

  @javascript
  Scenario: A teacher excludes a supported activity and includes it again
    Given I am on the "PAGE1" "Activity editing" page logged in as "teacher1"
    And I expand all fieldsets
    When I set the field "Exclude this activity from Shula AI" to "1"
    And I press "Save and return to course"
    And I am on the "PAGE1" "Activity editing" page
    And I expand all fieldsets
    Then the field "Exclude this activity from Shula AI" matches value "1"
    And I set the field "Exclude this activity from Shula AI" to "0"
    And I press "Save and return to course"
    And I am on the "PAGE1" "Activity editing" page
    And I expand all fieldsets
    And the field "Exclude this activity from Shula AI" matches value "0"
    And I log in as "admin"
    And I navigate to "Reports > Logs" in site administration
    And I press "Get these logs"
    And I should see "Activity excluded from Shula AI"
    And I should see "Activity included in Shula AI again"

  Scenario: An unsupported activity has no Shula AI setting
    When I am on the "CHOICE1" "Activity editing" page logged in as "teacher1"
    Then I should not see "Exclude this activity from Shula AI"

  Scenario: An activity in a course where Shula AI is off has no Shula AI setting
    Given Shula AI is turned off for the course "C1"
    When I am on the "PAGE1" "Activity editing" page logged in as "teacher1"
    Then I should not see "Exclude this activity from Shula AI"
