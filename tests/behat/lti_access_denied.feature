@local @local_shula @javascript
Feature: Shula refuses launches from a course where Shula AI is off
  In order to keep students out of Shula AI where it is turned off
  As an administrator
  I need Shula to hear each course's state, so it refuses launches with a message

  Background:
    Given the Shula backend stub is configured
    And the following "categories" exist:
      | name | category | idnumber |
      | On   | 0        | ON       |
      | Off  | 0        | OFF      |
    And the Shula AI setting of category "ON" is "enabled"
    And the Shula AI setting of category "OFF" is "disabled"
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | ON       |
      | Course 2 | C2        | OFF      |
      | Course 3 | C3        | ON       |
    And the following "users" exist:
      | username        | firstname | lastname |
      | student1        | Student   | One      |
      | teacher1        | Teacher   | One      |
      | editingteacher1 | Editing   | Teacher  |
    And the following "course enrolments" exist:
      | user            | course | role           |
      | student1        | C1     | student        |
      | student1        | C2     | student        |
      | teacher1        | C2     | teacher        |
      | editingteacher1 | C2     | editingteacher |
      | student1        | C3     | student        |
    And the course "C1" has the Shula tool "Shula 1"
    And the course "C2" has the Shula tool "Shula 2"

  Scenario Outline: A course under a disabled category is refused for every role
    Given the queued Shula messages are sent
    And the Shula backend stub should hold "disabled" for the course "C2"
    When I am on the "Course 2" "Course" page logged in as "<user>"
    And I click on "Shula 2" "link" in the "region-main" "region"
    Then I should see "Shula AI is turned off for this course. Please contact your administrator."
    And I should not see "Shula AI is ready for course"

    Examples:
      | user            |
      | student1        |
      | teacher1        |
      | editingteacher1 |

  Scenario: A course turned off at course level is refused, and turning it on again lets students in
    Given Shula AI is turned off for the course "C3"
    And the course "C3" has the Shula tool "Shula 3"
    And the queued Shula messages are sent
    And the Shula backend stub should hold "disabled" for the course "C3"
    When I am on the "Course 3" "Course" page logged in as "student1"
    And I click on "Shula 3" "link" in the "region-main" "region"
    Then I should see "Shula AI is turned off for this course. Please contact your administrator."
    And I am on the "C3" "Course editing" page logged in as "admin"
    And I expand all fieldsets
    And I set the field "Turn off Shula AI for this course" to "0"
    And I press "Save and display"
    And the queued Shula messages are sent
    And the Shula backend stub should hold "enabled" for the course "C3"
    And I am on the "Course 3" "Course" page logged in as "student1"
    And I click on "Shula 3" "link" in the "region-main" "region"
    And I should see "Shula AI is ready for course"

  Scenario: An excluded activity does not stop launches from its course
    Given the following "activities" exist:
      | activity | name            | course | idnumber |
      | page     | Private notes   | C1     | PAGE1    |
      | page     | Public syllabus | C1     | PAGE2    |
    And I am on the "PAGE1" "Activity editing" page logged in as "admin"
    And I expand all fieldsets
    And I set the field "Exclude this activity from Shula AI" to "1"
    And I press "Save and return to course"
    And the queued Shula messages are sent
    And the Shula backend stub should hold "enabled" for the course "C1"
    And the Shula backend stub should have excluded activity "PAGE1" in course "C1"
    And the Shula backend stub should hold activity "PAGE2" in course "C1"
    When I am on the "Course 1" "Course" page logged in as "student1"
    And I click on "Shula 1" "link" in the "region-main" "region"
    Then I should see "Shula AI is ready for course"
    And I should see "Public syllabus"
    And I should not see "Private notes"
