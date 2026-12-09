@local @local_shula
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

  Scenario: The scope has no default and must be chosen
    When I set the field "Disabled for this category and everything below it" to "1"
    And I press "Save changes"
    Then I should see "Choose what happens to the subcategories."
    And I should see "Shula AI is currently enabled here (set on Top)."

  Scenario: Disabling this category only keeps an enabled subcategory enabled
    When I set the field "Disabled for this category and everything below it" to "1"
    And I set the field "Disable this category only" to "1"
    And I press "Save changes"
    Then I should see "Shula AI setting saved."
    And I should see "Shula AI is currently disabled here (set on Top)."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently enabled here (set on Child)."
    And I open the Shula AI page of category "OTHER"
    And I should see "Shula AI is currently disabled here (set on Top)."

  Scenario: Disabling and resetting asks for confirmation with the counts, then disables the whole tree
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

  Scenario: Cancelling the confirmation changes nothing
    When I set the field "Disabled for this category and everything below it" to "1"
    And I set the field "Disable this category and reset all subcategories" to "1"
    And I press "Save changes"
    And I press "Cancel"
    Then I should see "Shula AI is currently enabled here (set on Top)."
    And I open the Shula AI page of category "CHILD"
    And I should see "Shula AI is currently enabled here (set on Child)."
