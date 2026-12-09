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
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

/**
 * Class packaging_test
 *
 * @group local_shula
 * @coversNothing
 */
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
     * The plugin archive includes its licence and the files Moodle needs to install and configure it.
     *
     * @return void
     */
    public function test_distribution_files_are_present(): void {
        $dir = \core_component::get_plugin_directory('local', 'shula');
        $files = [
            'LICENSE', 'README.md', 'version.php', 'settings.php', 'db/install.xml', 'lang/en/local_shula.php',
        ];

        foreach ($files as $file) {
            $this->assertFileExists($dir . '/' . $file);
        }

        $license = file_get_contents($dir . '/LICENSE');
        $this->assertStringContainsString('GNU GENERAL PUBLIC LICENSE', $license);
        $this->assertStringContainsString('Version 3, 29 June 2007', $license);
        $this->assertStringContainsString('END OF TERMS AND CONDITIONS', $license);
    }

    /**
     * The plugin does not need its own Composer installation step.
     *
     * @return void
     */
    public function test_the_plugin_has_no_composer_manifest(): void {
        $dir = \core_component::get_plugin_directory('local', 'shula');

        $this->assertFileDoesNotExist($dir . '/composer.json');
        $this->assertFileDoesNotExist($dir . '/composer.lock');
    }

    /**
     * Moodle's plugin metadata and the documentation declare the same supported release.
     *
     * @return void
     */
    public function test_metadata_matches_the_supported_moodle_release(): void {
        $dir = \core_component::get_plugin_directory('local', 'shula');
        $version = file_get_contents($dir . '/version.php');
        $readme = file_get_contents($dir . '/README.md');

        $this->assertMatchesRegularExpression('/\$plugin->component\s*=\s*\'local_shula\';/', $version);
        $this->assertMatchesRegularExpression('/\$plugin->requires\s*=\s*2024100700;/', $version);
        $this->assertMatchesRegularExpression('/\$plugin->supported\s*=\s*\[405,\s*405\]/', $version);
        $this->assertStringContainsString('Moodle 4.5', $readme);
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
