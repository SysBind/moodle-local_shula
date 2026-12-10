<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Behat steps for the Shula AI settings.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');
require_once(__DIR__ . '/fixtures/backend_stub_store.php');

use Behat\Mink\Exception\ExpectationException;
use local_shula\service\category_state;
use local_shula\tests\behat\backend_stub_store;

/**
 * Class behat_local_shula
 */
class behat_local_shula extends behat_base {
    /** The stub's path on the Behat site. */
    private const STUB = '/local/shula/tests/behat/fixtures/backend_stub.php';

    /**
     * Points the plugin at the Behat backend stub, and empties it.
     *
     * @Given /^the Shula backend stub is configured$/
     * @return void
     */
    public function the_shula_backend_stub_is_configured(): void {
        global $CFG;
        $host = parse_url($CFG->wwwroot, PHP_URL_HOST);
        $port = parse_url($CFG->wwwroot, PHP_URL_PORT);
        set_config('shula_institution_id', '00000000-0000-4000-8000-000000000000', 'local_shula');
        set_config('shula_lti_identifier', $host . ($port ? ':' . $port : ''), 'local_shula');
        set_config('shula_webhook_endpoint', $CFG->wwwroot . self::STUB, 'local_shula');
        set_config('shula_webhook_secret', 'behat-secret', 'local_shula');
        // The stub is on this site's own host.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        (new backend_stub_store())->reset();
    }

    /**
     * Sets a category's Shula AI setting.
     *
     * @Given /^the Shula AI setting of category "(?P<idnumber>(?:[^"]|\\")*)" is "(?P<state>enabled|disabled|inherit)"$/
     * @param string $idnumber The category idnumber.
     * @param string $state    enabled, disabled or inherit.
     * @return void
     */
    public function the_shula_ai_setting_of_category_is(string $idnumber, string $state): void {
        $states = ['enabled' => true, 'disabled' => false, 'inherit' => null];
        category_state::set_explicit($this->category_id($idnumber), $states[$state]);
    }

    /**
     * Turns Shula AI off for one course.
     *
     * @Given /^Shula AI is turned off for the course "(?P<shortname>(?:[^"]|\\")*)"$/
     * @param string $shortname The course short name.
     * @return void
     */
    public function shula_ai_is_turned_off_for_the_course(string $shortname): void {
        category_state::set_course_override($this->course_id($shortname), false);
    }

    /**
     * Runs the queued tasks, after dropping the settings the test runner holds
     * in memory, so settings saved through the browser count.
     *
     * The test runner is one long process: Moodle keeps the settings it has
     * read in memory, so a change saved by a page would otherwise go unseen.
     *
     * @Given /^the queued Shula messages are sent$/
     * @return void
     */
    public function the_queued_shula_messages_are_sent(): void {
        \cache_factory::reset();
        category_state::reset_caches();
        $this->execute('behat_general::i_run_all_adhoc_tasks');
    }

    /**
     * Adds a Shula tool to a course, opening in the same window.
     *
     * @Given /^the course "(?P<shortname>(?:[^"]|\\")*)" has the Shula tool "(?P<name>(?:[^"]|\\")*)"$/
     * @param string $shortname The course short name.
     * @param string $name      The activity name.
     * @return void
     */
    public function the_course_has_the_shula_tool(string $shortname, string $name): void {
        global $CFG;
        $generator = testing_util::get_data_generator();
        $generator->create_module('lti', [
            'course' => $this->course_id($shortname),
            'name' => $name,
            'toolurl' => $CFG->wwwroot . self::STUB,
            // LTI_LAUNCH_CONTAINER_REPLACE_MOODLE_WINDOW.
            'launchcontainer' => 5,
        ]);
    }

    /**
     * Opens a category's Shula AI page.
     *
     * @When /^I open the Shula AI page of category "(?P<idnumber>(?:[^"]|\\")*)"$/
     * @param string $idnumber The category idnumber.
     * @return void
     */
    public function i_open_the_shula_ai_page_of_category(string $idnumber): void {
        $this->execute('behat_general::i_visit', ['/local/shula/category.php?id=' . $this->category_id($idnumber)]);
    }

    /**
     * Opens a category's Shula AI page, or its reset confirmation without a
     * session key, directly, and checks the page refuses it with the message.
     *
     * The error page is left at once, so the step after it does not stop on it.
     *
     * @Then /^the Shula AI page of category "([^"]*)"( confirming a reset|) refuses me with "([^"]*)"$/
     * @param string $idnumber The category idnumber.
     * @param string $confirm  Not empty to post the reset confirmation, without a session key.
     * @param string $message  Text the refusal shows.
     * @return void
     * @throws ExpectationException When the page opens.
     */
    public function the_shula_ai_page_of_category_refuses_me_with(string $idnumber, string $confirm, string $message): void {
        $params = ['id' => $this->category_id($idnumber)] + ($confirm ? ['confirm' => 1] : []);
        $session = $this->getSession();
        $session->visit($this->locate_path((new moodle_url('/local/shula/category.php', $params))->out_as_local_url(false)));
        $text = $session->getPage()->getText();
        $session->visit($this->locate_path('/'));
        if (strpos($text, $message) === false) {
            throw new ExpectationException("The Shula AI page was not refused with '{$message}'.", $session);
        }
    }

    /**
     * Checks the last state the stub received for a course.
     *
     * @Then /^the Shula backend stub should hold "(?P<state>enabled|disabled)" for the course "(?P<shortname>(?:[^"]|\\")*)"$/
     * @param string $state     enabled or disabled.
     * @param string $shortname The course short name.
     * @return void
     * @throws ExpectationException When it holds another state.
     */
    public function the_shula_backend_stub_should_hold_for_the_course(string $state, string $shortname): void {
        $held = (new backend_stub_store())->state($this->course_id($shortname));
        if ($held !== $state) {
            throw new ExpectationException("The stub holds '" . ($held ?? 'nothing') . "' for {$shortname}.", $this->getSession());
        }
    }

    /**
     * Returns a category's id.
     *
     * @param string $idnumber The category idnumber.
     * @return int The id.
     */
    private function category_id(string $idnumber): int {
        global $DB;
        return (int)$DB->get_field('course_categories', 'id', ['idnumber' => $idnumber], MUST_EXIST);
    }

    /**
     * Returns a course's id.
     *
     * @param string $shortname The course short name.
     * @return int The id.
     */
    private function course_id(string $shortname): int {
        global $DB;
        return (int)$DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
    }
}
