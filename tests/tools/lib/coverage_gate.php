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
 * The line coverage gate for the classes Phase 5 added or changed.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\devtools;

defined('MOODLE_INTERNAL') || die();

/**
 * Class coverage_gate
 *
 * Reads a Clover report and checks the line coverage of a list of plugin
 * files against a threshold.
 */
final class coverage_gate {
    /**
     * Reads the gate's configuration.
     *
     * @param string $file The JSON file: {"threshold": 100, "files": ["classes/x.php", ...]}.
     * @return array{threshold: float, files: string[]} The configuration.
     * @throws \InvalidArgumentException For a missing or malformed file.
     */
    public static function config(string $file): array {
        $config = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($config) || !isset($config['files']) || !is_array($config['files'])) {
            throw new \InvalidArgumentException('The gate configuration must be a JSON object with a "files" list.');
        }
        $files = [];
        foreach ($config['files'] as $path) {
            $files[] = cli_io::path($path, 'files');
        }
        return ['threshold' => (float)($config['threshold'] ?? 100), 'files' => $files];
    }

    /**
     * Measures each file's line coverage.
     *
     * Lines before a class file's class declaration (its MOODLE_INTERNAL
     * check and require_once) run when PHPUnit first loads the class to read
     * its attributes, before any coverage is recorded, so they are not counted.
     *
     * @param string   $clover     The Clover XML report.
     * @param string   $pluginroot The plugin directory, to read class declarations.
     * @param string[] $files      The files, relative to the plugin.
     * @param float    $threshold  The minimum percentage for each file.
     * @return array{ok: bool, threshold: float, files: array[]} The result.
     * @throws \InvalidArgumentException For an unreadable report.
     */
    public static function evaluate(string $clover, string $pluginroot, array $files, float $threshold): array {
        $previous = libxml_use_internal_errors(true);
        $xml = is_file($clover) ? simplexml_load_file($clover, 'SimpleXMLElement', LIBXML_NONET) : false;
        libxml_use_internal_errors($previous);
        if (!$xml) {
            throw new \InvalidArgumentException('Cannot read the Clover report.');
        }

        $byfile = [];
        foreach ($xml->xpath('//file') as $node) {
            $byfile[(string)$node['name']] = $node;
        }

        $results = [];
        $ok = true;
        foreach ($files as $relative) {
            $node = self::find($byfile, $relative);
            if ($node === null) {
                $results[] = ['file' => $relative, 'statements' => 0, 'covered' => 0, 'percent' => 0.0,
                    'missed' => [], 'ok' => false, 'reason' => 'not in the report'];
                $ok = false;
                continue;
            }
            $start = self::class_line($pluginroot . '/' . $relative);
            $statements = 0;
            $missed = [];
            foreach ($node->line as $line) {
                if ((string)$line['type'] !== 'stmt' || (int)$line['num'] < $start) {
                    continue;
                }
                $statements++;
                if ((int)$line['count'] === 0) {
                    $missed[] = (int)$line['num'];
                }
            }
            $covered = $statements - count($missed);
            $percent = $statements ? round(100 * $covered / $statements, 2) : 100.0;
            $fileok = $percent >= $threshold;
            $ok = $ok && $fileok;
            $results[] = ['file' => $relative, 'statements' => $statements, 'covered' => $covered,
                'percent' => $percent, 'missed' => $missed, 'ok' => $fileok];
        }
        return ['ok' => $ok, 'threshold' => $threshold, 'files' => $results];
    }

    /**
     * Finds a plugin file in the report, whatever directory the plugin was
     * installed in.
     *
     * @param array<string, \SimpleXMLElement> $byfile   The report's files by path.
     * @param string                          $relative The file, relative to the plugin.
     * @return \SimpleXMLElement|null The file's node.
     */
    private static function find(array $byfile, string $relative): ?\SimpleXMLElement {
        foreach ($byfile as $name => $node) {
            if (substr($name, -strlen('/' . $relative)) === '/' . $relative) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Returns the line of a file's class, interface or trait declaration.
     *
     * @param string $file The file.
     * @return int The line, or 1 for a file with none.
     */
    private static function class_line(string $file): int {
        foreach (is_file($file) ? (file($file) ?: []) : [] as $index => $line) {
            if (preg_match('/^(final |abstract )?(class|interface|trait|enum) /', $line)) {
                return $index + 1;
            }
        }
        return 1;
    }
}
