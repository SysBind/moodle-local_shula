@local @local_shula
Feature: The Shula webhook endpoint accepts only https addresses
  In order to keep course content on encrypted connections
  As an admin
  I can save an https webhook endpoint and nothing else

  Background:
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > Shula AI" in site administration

  Scenario: A plain http endpoint is refused
    When I set the field "s_local_shula_shula_webhook_endpoint" to "http://shula.example.com/api/v1/webhook/moodle/"
    And I press "Save changes"
    Then I should see "Enter the full https address of the Shula webhook"
    And I navigate to "Plugins > Local plugins > Shula AI" in site administration
    And the field "s_local_shula_shula_webhook_endpoint" matches value ""

  Scenario: An https endpoint is saved
    When I set the field "s_local_shula_shula_webhook_endpoint" to "https://shula.example.com/api/v1/webhook/moodle/"
    And I press "Save changes"
    Then I should see "Changes saved"
    And the field "s_local_shula_shula_webhook_endpoint" matches value "https://shula.example.com/api/v1/webhook/moodle/"
