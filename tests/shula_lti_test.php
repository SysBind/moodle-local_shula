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
 * Tests for course detection by the Shula tool's host.
 *
 * A course is a Shula course when one of its External tool activities uses a
 * tool whose URL is on the configured host: the host compared exactly, in any
 * case, and the port only when the setting gives one. The URLs read are the
 * tool type's base URL and the activity's own launch URLs; the tool type's
 * other configuration values are not read.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\shula_lti;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lti/locallib.php');
require_once($CFG->libdir . '/adminlib.php');

/**
 * Class shula_lti_test
 *
 * @group local_shula
 * @covers \local_shula\service\shula_lti
 * @covers \local_shula\admin\tool_host_setting
 */
final class shula_lti_test extends advanced_testcase {
    /**
     * Resets the database after every test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Creates a course with one activity of a new site tool.
     *
     * @param string $baseurl The tool's URL.
     * @param array  $config  Further tool configuration, keyed with the lti_ prefix.
     * @return int The course id.
     */
    private function course_with_site_tool(string $baseurl, array $config = []): int {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_lti');
        $typeid = $generator->create_tool_types([
            'name' => 'Tool',
            'baseurl' => $baseurl,
            'state' => LTI_TOOL_STATE_CONFIGURED,
        ] + $config);
        $generator->create_instance(['course' => $course->id, 'typeid' => $typeid]);
        return (int)$course->id;
    }

    /**
     * Creates a course with one activity that carries its own launch URLs and
     * no tool type, as activities configured by hand before Moodle 4.3 do.
     *
     * @param array $urls The activity's toolurl and/or securetoolurl.
     * @return int The course id.
     */
    private function course_with_own_urls(array $urls): int {
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->get_plugin_generator('mod_lti')->create_instance(['course' => $course->id] + $urls);
        return (int)$course->id;
    }

    /**
     * Returns the setting as the settings page builds it.
     *
     * @return \admin_setting The Shula tool host setting.
     */
    private function setting(): \admin_setting {
        $this->setAdminUser();
        foreach (admin_get_root(true, true)->locate('local_shula')->settings as $setting) {
            if ($setting->plugin === 'local_shula' && $setting->name === 'shula_lti_identifier') {
                return $setting;
            }
        }
        $this->fail('The settings page has no Shula tool host setting.');
    }

    /**
     * A tool on the configured host and port is detected, which is local
     * course 2's shape: an activity of a site tool, with no URL of its own.
     *
     * @return void
     */
    public function test_a_tool_on_the_host_and_port_is_detected(): void {
        $courseid = $this->course_with_site_tool('http://localhost:8000/lti/launch/');

        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'localhost:8000'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'localhost'), 'no port given: any port');
    }

    /**
     * A port given in the setting must be the tool's port.
     *
     * @return void
     */
    public function test_a_port_in_the_setting_must_match(): void {
        $courseid = $this->course_with_site_tool('http://localhost:9000/lti/launch/');

        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'localhost:8000'));
    }

    /**
     * A URL without a port is on its scheme's default port.
     *
     * @return void
     */
    public function test_a_url_without_a_port_has_its_schemes_default(): void {
        $https = $this->course_with_site_tool('https://tool.example.com/lti');
        $http = $this->course_with_site_tool('http://tool.example.com/lti');

        $this->assertTrue(shula_lti::course_uses_shula_lti($https, 'tool.example.com:443'));
        $this->assertFalse(shula_lti::course_uses_shula_lti($https, 'tool.example.com:80'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($http, 'tool.example.com:80'));
        $this->assertFalse(shula_lti::course_uses_shula_lti($http, 'tool.example.com:443'));
    }

    /**
     * The host matches in any case, on every database, and with or without the
     * trailing dot of a fully qualified name.
     *
     * @return void
     */
    public function test_the_host_matches_whatever_its_case(): void {
        $mixed = $this->course_with_site_tool('https://Shula-AI.com/lti/launch/');
        $lower = $this->course_with_site_tool('https://shula-ai.com/lti/launch/');

        $this->assertTrue(shula_lti::course_uses_shula_lti($mixed, 'shula-ai.com'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($lower, 'Shula-AI.com'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($lower, 'shula-ai.com.'));
    }

    /**
     * A host that only contains the configured one is another host.
     *
     * @return void
     */
    public function test_a_look_alike_host_is_not_detected(): void {
        foreach (['https://shula-ai.com.evil.example/lti', 'https://notshula-ai.com/lti'] as $baseurl) {
            $courseid = $this->course_with_site_tool($baseurl);
            $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com'), $baseurl);
        }
    }

    /**
     * The configured host inside another host's path or query is not the
     * tool's host.
     *
     * @return void
     */
    public function test_the_host_in_a_path_or_query_is_not_detected(): void {
        $query = $this->course_with_site_tool('https://lms.example.edu/launch?next=https://shula-ai.com/');
        $path = $this->course_with_own_urls(['toolurl' => 'https://lms.example.edu/shula-ai.com/lti']);

        $this->assertFalse(shula_lti::course_uses_shula_lti($query, 'shula-ai.com'));
        $this->assertFalse(shula_lti::course_uses_shula_lti($path, 'shula-ai.com'));
    }

    /**
     * The tool type's other configuration values are not read.
     *
     * The local Shula tool's URLs are on localhost:8000, and only its key set
     * URL is on host.docker.internal, the host the setting's old description
     * gave as the example for development.
     *
     * @return void
     */
    public function test_tool_configuration_values_are_not_read(): void {
        $courseid = $this->course_with_site_tool('http://localhost:8000/lti/launch/', [
            'lti_publickeyset' => 'http://host.docker.internal:8000/lti/jwks/',
        ]);

        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'host.docker.internal'));
    }

    /**
     * A course's own copy of the tool is detected like the site tool.
     *
     * @return void
     */
    public function test_a_course_tool_is_detected(): void {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_lti');
        $typeid = $generator->create_course_tool_types([
            'name' => 'Course tool',
            'baseurl' => 'https://shula-ai.com/lti/launch/',
            'course' => $course->id,
        ]);
        $generator->create_instance(['course' => $course->id, 'typeid' => $typeid]);

        $this->assertTrue(shula_lti::course_uses_shula_lti((int)$course->id, 'shula-ai.com'));
    }

    /**
     * An activity with its own launch URL is detected by that URL: either one,
     * and one stored without a scheme, which mod_lti reads as http.
     *
     * @return void
     */
    public function test_an_activity_with_its_own_url_is_detected(): void {
        global $DB;

        $toolurl = $this->course_with_own_urls(['toolurl' => 'https://shula-ai.com/lti/launch']);
        $secure = $this->course_with_own_urls(['securetoolurl' => 'https://shula-ai.com/lti/launch']);
        $schemeless = $this->course_with_own_urls(['toolurl' => 'https://shula-ai.com/lti/launch']);
        $DB->set_field('lti', 'toolurl', 'shula-ai.com/lti/launch', ['course' => $schemeless]);

        $this->assertTrue(shula_lti::course_uses_shula_lti($toolurl, 'shula-ai.com'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($secure, 'shula-ai.com'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($schemeless, 'shula-ai.com'));
    }

    /**
     * Asked about every tool but one, a course uses Shula only when another
     * of its tools is on the host.
     *
     * That tells the first Shula tool in a course from one added later.
     *
     * @return void
     */
    public function test_one_tool_can_be_left_out_of_the_answer(): void {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_lti');
        $courseid = $this->course_with_own_urls(['toolurl' => 'https://shula-ai.com/lti/launch']);
        $first = (int)$DB->get_field('lti', 'id', ['course' => $courseid], MUST_EXIST);

        // With no tool left out, or none named, the answer is the usual one.
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com'));
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', null));
        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', $first));

        // Another vendor's tool in the course is not a Shula tool.
        $vendor = (int)$generator->create_instance([
            'course'  => $courseid,
            'toolurl' => 'https://vendor.example.org/launch',
        ])->id;
        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', $first));
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', $vendor));

        // A second Shula tool, of a site tool this time, by the same URL rule.
        $typeid = $generator->create_tool_types([
            'name'    => 'Tool',
            'baseurl' => 'https://Shula-AI.com/lti/launch/',
            'state'   => LTI_TOOL_STATE_CONFIGURED,
        ]);
        $second = (int)$generator->create_instance(['course' => $courseid, 'typeid' => $typeid])->id;
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', $first));
        $this->assertTrue(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com', $second));

        // A tool of another course is not counted, and leaving it out changes nothing.
        $othercourseid = $this->course_with_own_urls(['toolurl' => 'https://vendor.example.org/launch']);
        $this->assertFalse(shula_lti::course_uses_shula_lti($othercourseid, 'shula-ai.com', $first));
        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'not a host', $vendor));
    }

    /**
     * An activity whose tool type was deleted carries no URL left to match;
     * the deletion notice relies on the course registry, not on this check.
     *
     * @return void
     */
    public function test_an_activity_whose_tool_was_deleted_is_not_detected(): void {
        global $DB;

        $courseid = $this->course_with_site_tool('https://shula-ai.com/lti/launch/');
        lti_delete_type((int)$DB->get_field('lti', 'typeid', ['course' => $courseid]));

        $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, 'shula-ai.com'));
    }

    /**
     * A setting that is not a host, with an optional port, detects nothing,
     * even in a course whose tool is on the host it names. The settings page
     * refuses such a value; this is one stored from the command line, or left
     * by plugin 1.4, which matched it as a fragment of the tool's URL.
     *
     * @return void
     */
    public function test_a_setting_that_is_not_a_host_detects_nothing(): void {
        $courseid = $this->course_with_site_tool('https://shula-ai.com/lti/launch/');

        foreach (['', '%', 'https://shula-ai.com', 'shula-ai.com/lti', 'shula-ai.com:99999'] as $setting) {
            $this->assertFalse(shula_lti::course_uses_shula_lti($courseid, $setting), var_export($setting, true));
        }
    }

    /**
     * The settings page saves a host, with or without a port, and an empty
     * value.
     *
     * @return void
     */
    public function test_the_setting_accepts_a_host_with_or_without_a_port(): void {
        $setting = $this->setting();

        foreach (['localhost:8000', 'staging.shula-ai.com', '10.0.0.5:8443', ''] as $value) {
            $this->assertSame('', $setting->write_setting($value), var_export($value, true));
            $this->assertSame($value, get_config('local_shula', 'shula_lti_identifier'));
        }
    }

    /**
     * The settings page refuses anything else, keeps the stored value, and
     * says what it expects rather than core's generic message.
     *
     * @return void
     */
    public function test_the_setting_refuses_anything_else(): void {
        $setting = $this->setting();
        set_config('shula_lti_identifier', 'kept.example', 'local_shula');

        $refused = ['localhost:8000/lti', 'https://shula-ai.com', 'shula-ai.com:0', 'shula-ai.com:65536',
            'shula-ai.com:', ':8000', '%', 'shula ai.com', '[::1]:8000'];
        foreach ($refused as $value) {
            $error = $setting->write_setting($value);
            $this->assertNotSame('', $error, $value);
            $this->assertNotSame(get_string('validateerror', 'admin'), $error, $value);
            $this->assertSame('kept.example', get_config('local_shula', 'shula_lti_identifier'), $value);
        }
    }

    /**
     * A new site detects no course until the admin enters the tool's host.
     *
     * @return void
     */
    public function test_the_setting_is_empty_by_default(): void {
        $this->assertSame('', $this->setting()->get_defaultsetting());
    }
}
