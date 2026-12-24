@local @local_shula @javascript
Feature: Choose what happens to the subcategories when a category is disabled
  In order to turn Shula AI off for a whole tree, or for one category only
  As a category manager
  I need to choose the scope every time I disable a category

  Background:
    Given the following "categories" exist:
      | name   | category | idnumber |
      | Top    | 0        | TOP      |
      | Child  | TOP      | CHILD    |
      | Other  | TOP      | OTHER    |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | TOP      |
      | Course 2 | C2        | CHILD    |
      | Course 3 | C3        | OTHER    |
    And the Shula AI setting of category "TOP" is "enabled"
    And the Shula AI setting of category "CHILD" is "enabled"
    And I log in as "admin"
    And I open the Shula AI page of category "TOP"

  Scenario: The scope choice opens when Disabled is chosen
    Given I should not see "What should happen to the subcategories?"
    And I should not see "Disable this category only"
    When I set the field "Disabled for this category and everything below it" to "1"
    Then I should see "What should happen to the subcategories?"
    And I should see "Disable this category and reset all subcategories"
    And I should see "Disable this category only"
    And the field "Disable this category only" matches value "0"
    And the field "Disable this category and reset all subcategories" matches value "0"
    And I set the field "Enabled for this category and everything below it" to "1"
    And I should not see "Disable this category only"

  Scenario: The scope has no default and must be chosen
    When I set the field "Disabled for this category and everything below it" to "1"
    And I press "Save changes"
    Then I should see "Choose what happens to the subcategories."
    And I should see "Shula AI is currently enabled here (set on Top)."

  Scenario: Disabling this category only keeps an enabled subcategory, course overrides and activity exclusions
    Given Shula AI is turned off for the course "C1"
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | page     | Notes 2 | C2     | PAGE2    |
    And the activity "PAGE2" is excluded from Shula AI
    When I set the field "Disabled for this category and everything below it" to "1"
    And I set the field "Disable this category only" to "1"
    And I press "Save changes"
    Then I should see "Shula AI setting saved."
    And I should see "Shula AI is currently disabled here (set on Top)."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently enabled here (set on Child)."
    And I open the Shula AI page of category "OTHER"
    And I should see "Shula AI is currently disabled here (set on Top)."
    And I am on the "PAGE2" "Activity editing" page
    And I expand all fieldsets
    And the field "Exclude this activity from Shula AI" matches value "1"
    And I open the Shula AI page of category "TOP"
    And I set the field "Enabled for this category and everything below it" to "1"
    And I press "Save changes"
    And I am on the "C1" "Course editing" page
    And I expand all fieldsets
    And the field "Turn off Shula AI for this course" matches value "1"

  Scenario: Disabling and resetting asks for confirmation with the counts, then resets the whole tree
    Given Shula AI is turned off for the course "C2"
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | page     | Notes 1 | C1     | PAGE1    |
    And the activity "PAGE1" is excluded from Shula AI
    When I set the field "Disabled for this category and everything below it" to "1"
    And I set the field "Disable this category and reset all subcategories" to "1"
    And I press "Save changes"
    Then I should see "This clears the Shula AI setting on 1 of 2 subcategories and turns Shula AI off for 3 courses. Continue?"
    And I press "Disable and reset"
    And I should see "Shula AI setting saved."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently disabled here (set on Top)."
    And I navigate to "Reports > Logs" in site administration
    And I press "Get these logs"
    And I should see "Shula AI category disabled"
    And I should see "Shula AI subcategory settings reset"
    And I should see "Shula AI subcategory reset confirmation viewed"
    And I open the Shula AI page of category "TOP"
    And I set the field "Enabled for this category and everything below it" to "1"
    And I press "Save changes"
    And I am on the "C2" "Course editing" page
    And I expand all fieldsets
    And the field "Turn off Shula AI for this course" matches value "0"
    And I am on the "PAGE1" "Activity editing" page
    And I expand all fieldsets
    And the field "Exclude this activity from Shula AI" matches value "0"

  Scenario: Cancelling the confirmation changes nothing
    When I set the field "Disabled for this category and everything below it" to "1"
    And I set the field "Disable this category and reset all subcategories" to "1"
    And I press "Save changes"
    And I press "Cancel"
    Then I should see "Shula AI is currently enabled here (set on Top)."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently enabled here (set on Child)."

  Scenario: The reset confirmation is refused without a session key or the capability
    Given the following "users" exist:
      | username | firstname | lastname |
      | sibman   | Sibling   | Manager  |
    And the following "categories" exist:
      | name    | category | idnumber |
      | Sibling | 0        | SIB      |
    And the following "role assigns" exist:
      | user   | role    | contextlevel | reference |
      | sibman | manager | Category     | SIB       |
    When the Shula AI page of category "TOP" confirming a reset refuses me with "A required parameter (sesskey) was missing"
    And I log in as "sibman"
    And the Shula AI page of category "TOP" refuses me with "Sorry, but you do not currently have permissions to do that (Manage categories)"
    And I log in as "admin"
    And I open the Shula AI page of category "CHILD"
    Then I should see "Shula AI is currently enabled here (set on Child)."
