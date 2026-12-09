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
 * The design-system inventory of a Moodle core, and the plugin's use of it.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\devtools;

defined('MOODLE_INTERNAL') || die();

/**
 * Class mds_inventory
 *
 * Lists the Moodle design system (mds-) classes a core ships, and the ones
 * the plugin uses, so a branch never uses a component its core lacks.
 */
final class mds_inventory {
    /** A design-system class name, not one completed by a Mustache tag ("mds-badge--{{type}}"). */
    private const CLASS_PATTERN = '/(?<![a-z0-9_-])(mds-[a-z0-9]+(?:[_-]+[a-z0-9]+)*)(?![a-z0-9])(?![_-]+\{\{)/';

    /** Directories never scanned. */
    private const SKIP = ['node_modules', 'vendor', '.git', 'tests', 'yui'];

    /**
     * Lists the design-system classes a core defines or uses in its own
     * templates.
     *
     * Read from the boost theme's SCSS, from the design-system bundle core
     * ships (its component registry) when there is one, and from core's
     * Mustache templates.
     *
     * @param string $root The Moodle root (the directory holding public/ on 5.1 and later).
     * @return array{classes: string[], sources: array<string, int>} The sorted
     *               classes, and how many each source contributed.
     * @throws \InvalidArgumentException When the root is not a Moodle root.
     */
    public static function scan(string $root): array {
        $public = is_dir($root . '/public') ? $root . '/public' : $root;
        if (!is_file($public . '/version.php') || !is_dir($public . '/theme/boost')) {
            throw new \InvalidArgumentException('Not a Moodle root: no version.php and theme/boost under it.');
        }
        $sources = [
            'theme_boost_scss' => [[$public . '/theme/boost/scss'], ['scss'], true],
            'design_system_bundle' => [[$root . '/lib/bundles/design-system', $public . '/lib/bundles/design-system'],
                ['scss', 'css'], true],
            'core_templates' => [[$public], ['mustache'], false],
        ];
        $classes = [];
        $counts = [];
        foreach ($sources as $name => [$dirs, $extensions, $definitions]) {
            $found = [];
            foreach ($dirs as $dir) {
                foreach (self::files($dir, $extensions) as $file) {
                    $found = array_merge($found, self::classes_in((string)file_get_contents($file), $definitions));
                }
            }
            $found = array_unique($found);
            $counts[$name] = count($found);
            $classes = array_merge($classes, $found);
        }
        $classes = array_values(array_unique($classes));
        sort($classes);
        return ['classes' => $classes, 'sources' => $counts];
    }

    /**
     * Lists the design-system classes the plugin uses, with where.
     *
     * @param string $pluginroot The plugin's directory.
     * @return array<string, string[]> Each class, with the files using it relative to the plugin.
     */
    public static function usage(string $pluginroot): array {
        $usage = [];
        foreach (['templates' => ['mustache'], 'classes' => ['php'], 'amd/src' => ['js']] as $dir => $extensions) {
            foreach (self::files($pluginroot . '/' . $dir, $extensions) as $file) {
                foreach (self::classes_in((string)file_get_contents($file), false) as $class) {
                    $usage[$class][] = substr($file, strlen($pluginroot) + 1);
                }
            }
        }
        foreach (glob($pluginroot . '/*.php') ?: [] as $file) {
            foreach (self::classes_in((string)file_get_contents($file), false) as $class) {
                $usage[$class][] = basename($file);
            }
        }
        ksort($usage);
        return array_map(function (array $files) {
            $files = array_values(array_unique($files));
            sort($files);
            return $files;
        }, $usage);
    }

    /**
     * Returns the used classes missing from an inventory.
     *
     * @param string[]                $inventory The inventory.
     * @param array<string, string[]> $usage     The plugin's use.
     * @return array<string, string[]> The missing classes, with where they are used.
     */
    public static function missing(array $inventory, array $usage): array {
        return array_diff_key($usage, array_flip($inventory));
    }

    /**
     * Reads an inventory file: one class per line, '#' comments ignored.
     *
     * @param string $file The file.
     * @return string[] The classes.
     * @throws \InvalidArgumentException When the file is missing.
     */
    public static function read(string $file): array {
        if (!is_file($file)) {
            throw new \InvalidArgumentException('No inventory file at ' . $file . '.');
        }
        $lines = array_map('trim', file($file) ?: []);
        return array_values(array_filter($lines, fn($line) => $line !== '' && $line[0] !== '#'));
    }

    /**
     * Renders an inventory file.
     *
     * @param string   $branch  The branch it describes.
     * @param string[] $classes The classes.
     * @return string The content.
     */
    public static function render(string $branch, array $classes): string {
        return "# Moodle design system classes available on {$branch}.\n"
            . "# Generated by tests/tools/mds_inventory.php; do not edit by hand.\n"
            . implode("\n", $classes) . "\n";
    }

    /**
     * Finds the classes in a text.
     *
     * @param string $text        The text.
     * @param bool   $definitions Whether to read CSS selectors (".mds-x") rather than uses.
     * @return string[] The classes.
     */
    private static function classes_in(string $text, bool $definitions): array {
        if ($definitions) {
            preg_match_all('/\.(mds-[a-z0-9]+(?:[_-]+[a-z0-9]+)*)/', $text, $matches);
        } else {
            preg_match_all(self::CLASS_PATTERN, $text, $matches);
        }
        return array_values(array_unique($matches[1]));
    }

    /**
     * Lists the files under a directory with some extensions.
     *
     * @param string   $dir        The directory.
     * @param string[] $extensions The extensions.
     * @return string[] The files, sorted.
     */
    private static function files(string $dir, array $extensions): array {
        if (!is_dir($dir)) {
            return [];
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            fn(\SplFileInfo $file) => !($file->isDir() && in_array($file->getFilename(), self::SKIP, true))
                && !$file->isLink()
        ));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }
}
