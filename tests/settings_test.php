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
 * Tests for the plugin's settings page.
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
require_once($CFG->libdir . '/adminlib.php');

/**
 * Class settings_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\admin\https_url_setting::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class settings_test extends advanced_testcase {
    /**
     * Returns one of the plugin's settings, as the settings page builds it.
     *
     * @param string $name The setting's name, without the plugin prefix.
     * @return \admin_setting The setting.
     */
    private function setting(string $name): \admin_setting {
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (admin_get_root(true, true)->locate('local_shula')->settings as $setting) {
            if ($setting->plugin === 'local_shula' && $setting->name === $name) {
                return $setting;
            }
        }
        $this->fail("The settings page has no {$name} setting.");
    }

    /**
     * A new site sends nothing until the admin enters the endpoint Shula gave
     * them: no default host receives course data from a site left unconfigured.
     *
     * @return void
     */
    public function test_the_webhook_endpoint_is_empty_by_default(): void {
        $this->assertSame('', $this->setting('shula_webhook_endpoint')->get_defaultsetting());
    }
    /**
     * The endpoint setting saves an https URL with a host, or nothing.
     *
     * @param string $value    The submitted value.
     * @param bool   $accepted Whether the setting saves it.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endpoint_provider')]
    public function test_the_webhook_endpoint_accepts_only_https(string $value, bool $accepted): void {
        $setting = $this->setting('shula_webhook_endpoint');
        $this->assertInstanceOf(\local_shula\admin\https_url_setting::class, $setting);

        $error = $setting->write_setting($value);

        if ($accepted) {
            $this->assertSame('', $error);
            $this->assertSame(trim($value), (string)get_config('local_shula', 'shula_webhook_endpoint'));
        } else {
            $this->assertSame(get_string('webhook_endpoint_https', 'local_shula'), $error);
            $this->assertSame('', (string)get_config('local_shula', 'shula_webhook_endpoint'));
        }
    }

    /**
     * Endpoint values, and whether the setting saves them.
     *
     * @return array Value and verdict by case name.
     */
    public static function endpoint_provider(): array {
        return [
            'empty'        => ['', true],
            'https'        => ['https://shula.invalid/api/v1/webhook/moodle/', true],
            'https upper'  => ['HTTPS://shula.invalid/hook', true],
            'plain http'   => ['http://shula.invalid/api/v1/webhook/moodle/', false],
            'no scheme'    => ['shula.invalid/api/v1/webhook/moodle/', false],
            'other scheme' => ['ftp://shula.invalid/', false],
            'no host'      => ['https:///hook', false],
            'unclean'      => ['https://shula.invalid/<script>', false],
            'user'         => ['https://user@shula.invalid/x', false],
            'user and password' => ['https://user:pass@shula.invalid/x', false],
        ];
    }
}
