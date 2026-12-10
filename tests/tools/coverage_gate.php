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
 * Fails when a class Phase 5 added or changed is not fully covered by the
 * PHPUnit suite.
 *
 * Developer tool, not part of the plugin's runtime. JSON out by default; run
 * "schema" for what it accepts. See tests/tools/AGENTS.md.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_shula\devtools\cli_io;
use local_shula\devtools\coverage_gate;

define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);

require(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/lib/cli_io.php');
require_once(__DIR__ . '/lib/coverage_gate.php');

exit(local_shula_coverage_gate_main(array_slice($_SERVER['argv'], 1), dirname(__DIR__, 2)));

/**
 * Runs the tool.
 *
 * @param string[] $argv       The arguments.
 * @param string   $pluginroot The plugin directory.
 * @return int The exit code: 0 the gate passed, 1 it failed, 2 a usage error.
 */
function local_shula_coverage_gate_main(array $argv, string $pluginroot): int {
    $fieldnames = ['file', 'statements', 'covered', 'percent', 'missed', 'ok', 'reason'];
    $schema = [
        'tool' => 'coverage_gate',
        'version' => 1,
        'commands' => [
            'schema' => ['description' => 'Prints this document.', 'mutates' => false, 'options' => []],
            'check' => ['description' => 'Checks each listed file against the threshold (exit 1 below it).',
                'mutates' => false, 'options' => [
                    'clover' => ['type' => 'path', 'required' => true, 'description' => 'The Clover XML report.'],
                    'config' => ['type' => 'path', 'default' => 'tests/tools/coverage-gate.json'],
                    'threshold' => ['type' => 'number', 'description' => 'Overrides the configured threshold.'],
                    'failures-only' => ['type' => 'bool'],
                    'fields' => ['type' => 'csv', 'enum' => $fieldnames], 'ndjson' => ['type' => 'bool']],
                'output' => ['ok' => 'bool', 'threshold' => 'number', 'files' => 'list<{file: string, statements: int, '
                    . 'covered: int, percent: number, missed: int[], ok: bool, reason?: string}>']],
        ],
        'input' => 'Flags (--name=value), or a JSON object with --json=\'{...}\' or on stdin with --json=-.',
        'exit_codes' => ['0' => 'gate passed', '1' => 'gate failed', '2' => 'usage error'],
    ];

    try {
        [$command, $options] = cli_io::parse($argv);
        $command = $command === '' ? 'schema' : $command;
        if ($command === 'schema') {
            echo cli_io::encode(['ok' => true] + $schema, null, false);
            return 0;
        }
        if ($command !== 'check') {
            throw new \InvalidArgumentException("Unknown command '{$command}'. Run 'schema'.");
        }
        $clover = cli_io::path($options['clover'] ?? null, 'clover');
        $configfile = isset($options['config']) ? cli_io::path($options['config'], 'config')
            : __DIR__ . '/coverage-gate.json';
        $config = coverage_gate::config($configfile);
        if (isset($options['threshold'])) {
            if (!is_numeric($options['threshold']) || $options['threshold'] < 0 || $options['threshold'] > 100) {
                throw new \InvalidArgumentException('--threshold must be a number from 0 to 100.');
            }
            $config['threshold'] = (float)$options['threshold'];
        }
        $fields = cli_io::fields($options['fields'] ?? null, $fieldnames);
        $result = coverage_gate::evaluate($clover, $pluginroot, $config['files'], $config['threshold']);
        $files = $result['files'];
        if (!empty($options['failures-only'])) {
            $files = array_values(array_filter($files, fn($file) => !$file['ok']));
        }
        $result['files'] = cli_io::mask($files, $fields);
        echo cli_io::encode($result, 'files', !empty($options['ndjson']));
        return $result['ok'] ? 0 : 1;
    } catch (\InvalidArgumentException $e) {
        echo cli_io::encode(cli_io::error('invalid_input', $e->getMessage()), null, false);
        return 2;
    }
}
