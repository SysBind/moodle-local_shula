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
 * Tests for the web service the plugin defines.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/upgradelib.php');

/**
 * Class services_test
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class services_test extends advanced_testcase {
    /**
     * The plugin installs one web service for Shula's file downloads: enabled,
     * open only to the users an admin authorises, able to download files and
     * nothing else. Shula reads course files through webservice/pluginfile.php,
     * which needs a service with file downloads on, and calls no web service
     * function.
     *
     * @return void
     */
    public function test_the_plugin_defines_a_file_download_service(): void {
        global $DB;

        $this->resetAfterTest();

        // Shula AI is off by default: these tests run in a category where it is on.

        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');

        \local_shula\service\category_state::reset_caches();
        // Install the service again from db/services.php, as a new site would:
        // the test then checks the file as it stands. An upgrade keeps an
        // existing service's enabled flag, which the admin may have changed,
        // so the service is removed first.
        $DB->delete_records('external_services', ['component' => 'local_shula']);
        external_update_descriptions('local_shula');

        $services = $DB->get_records('external_services', ['component' => 'local_shula']);
        $this->assertCount(1, $services);
        $service = reset($services);

        $this->assertSame('local_shula', $service->shortname);
        $this->assertEquals(1, $service->enabled);
        $this->assertEquals(1, $service->restrictedusers);
        $this->assertEquals(1, $service->downloadfiles);
        $this->assertEquals(0, $service->uploadfiles);
        $this->assertEmpty($service->requiredcapability);
        $this->assertSame(0, $DB->count_records('external_services_functions', ['externalserviceid' => $service->id]));
    }
}
