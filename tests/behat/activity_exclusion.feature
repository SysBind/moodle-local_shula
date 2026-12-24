@local @local_shula @javascript
Feature: Exclude one activity from Shula AI
  In order to keep one activity's material out of Shula AI
  As a teacher who manages activities
  I need a Shula AI setting on supported activities in courses where Shula AI is on

  Background:
    Given the following "categories" exist:
      | name | category | idnumber |
      | On   | 0        | ON       |
      | Off  | 0        | OFF      |
      | None | 0        | NONE     |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | ON       |
      | Course 2 | C2        | OFF      |
      | Course 3 | C3        | NONE     |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher1 | C2     | editingteacher |
      | teacher1 | C3     | editingteacher |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | page     | Notes   | C1     | PAGE1    |
      | choice   | Poll    | C1     | CHOICE1  |
      | page     | Notes 2 | C2     | PAGE2    |
      | page     | Notes 3 | C3     | PAGE3    |
    And the Shula AI setting of category "ON" is "enabled"
    And the Shula AI setting of category "OFF" is "disabled"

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

  Scenario: An activity in a category where Shula AI is off, or never set, has no Shula AI setting
    When I am on the "PAGE2" "Activity editing" page logged in as "teacher1"
    Then I should not see "Exclude this activity from Shula AI"
    And I am on the "PAGE3" "Activity editing" page
    And I should not see "Exclude this activity from Shula AI"

  Scenario: A user who cannot manage activities cannot access the Shula AI activity setting
    Given the following "users" exist:
      | username | firstname | lastname |
      | teacher2 | Teacher   | Two      |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | teacher2 | C1     | teacher |
    When I am on the "PAGE1" "Activity" page logged in as "teacher2"
    Then I should not see "Exclude this activity from Shula AI"
    And the activity editing page of "PAGE1" refuses me with "Sorry, but you do not currently have permissions to do that (Manage activities)"
