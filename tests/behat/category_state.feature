@local @local_shula
Feature: Turn Shula AI on and off for a course category
  In order to choose where Shula AI is used
  As a category manager
  I need a Shula AI setting on each category that the categories and courses below it inherit

  Background:
    Given the following "categories" exist:
      | name  | category | idnumber |
      | Top   | 0        | TOP      |
      | Child | TOP      | CHILD    |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | CHILD    |
    And the following "users" exist:
      | username | firstname | lastname |
      | catman   | Cat       | Manager  |
      | teacher1 | Teacher   | One      |
    And the following "role assigns" exist:
      | user   | role    | contextlevel | reference |
      | catman | manager | Category     | TOP       |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |

  Scenario: An untouched category tree has Shula AI off
    Given I log in as "catman"
    When I open the Shula AI page of category "CHILD"
    Then I should see "Shula AI for Child"
    And I should see "Shula AI is currently disabled here (site default)."
    And the field "Inherit from the parent category" matches value "1"

  Scenario: A category manager finds the setting in the category's More menu
    Given I am on the "TOP" "Category" page logged in as "catman"
    When I navigate to "Shula AI" in current page administration
    Then I should see "Shula AI for Top"
    And I should see "This applies to 1 subcategories and 1 courses."

  Scenario: A user who cannot manage the category is not offered the setting
    When I am on the "TOP" "Category" page logged in as "teacher1"
    Then "Shula AI" "link" should not exist

  Scenario: Enabling a category enables everything below it, and inherit undoes it
    Given I log in as "catman"
    And I open the Shula AI page of category "TOP"
    When I set the field "Enabled for this category and everything below it" to "1"
    And I press "Save changes"
    Then I should see "Shula AI setting saved."
    And I should see "Shula AI is currently enabled here (set on Top)."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently enabled here (set on Top)."
    And I open the Shula AI page of category "TOP"
    And I set the field "Inherit from the parent category" to "1"
    And I press "Save changes"
    And I should see "Shula AI is currently disabled here (site default)."

  Scenario: Category changes are logged
    Given I log in as "catman"
    And I open the Shula AI page of category "TOP"
    And I set the field "Enabled for this category and everything below it" to "1"
    And I press "Save changes"
    When I log in as "admin"
    And I navigate to "Reports > Logs" in site administration
    And I press "Get these logs"
    Then I should see "Shula AI category enabled"
    And I should see "Shula AI category settings viewed"
