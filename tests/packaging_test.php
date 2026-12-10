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
 * Tests for what the plugin package contains.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

/**
 * Class packaging_test
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class packaging_test extends advanced_testcase {
    /**
     * The plugin ships English strings only.
     *
     * Moodle's plugin rules: every other language is contributed on
     * lang.moodle.org once the plugin is approved, and sites receive it
     * through their language packs. The Hebrew and Arabic strings wait in the
     * repository's translations/local_shula/ until then.
     *
     * @return void
     */
    public function test_the_plugin_ships_english_strings_only(): void {
        $dir = \core_component::get_plugin_directory('local', 'shula');
        $languages = array_map('basename', glob($dir . '/lang/*', GLOB_ONLYDIR));

        $this->assertSame(['en'], $languages);
    }

    /**
     * The changelog's latest entry is the release version.php declares, so a
     * version bump cannot ship without its entry.
     *
     * @return void
     */
    public function test_the_changelog_opens_with_this_release(): void {
        $dir = \core_component::get_plugin_directory('local', 'shula');
        $release = \core_plugin_manager::instance()->get_plugin_info('local_shula')->release;

        $this->assertMatchesRegularExpression('/^## \[([^\]]+)\]/m', file_get_contents($dir . '/CHANGELOG.md'));
        preg_match('/^## \[([^\]]+)\]/m', file_get_contents($dir . '/CHANGELOG.md'), $latest);
        $this->assertSame($release, $latest[1]);
    }
}
