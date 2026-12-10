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
 * Lists the Moodle design system classes a core ships, and checks the
 * plugin uses no other.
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
use local_shula\devtools\mds_inventory;

define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);

require(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/lib/cli_io.php');
require_once(__DIR__ . '/lib/mds_inventory.php');

exit(local_shula_mds_inventory_main(array_slice($_SERVER['argv'], 1), $CFG->root ?? $CFG->dirroot, dirname(__DIR__, 2)));

/**
 * Runs the tool.
 *
 * @param string[] $argv       The arguments.
 * @param string   $moodleroot The Moodle root this plugin is installed in.
 * @param string   $pluginroot The plugin directory.
 * @return int The exit code: 0 done, 1 the check failed, 2 a usage error.
 */
function local_shula_mds_inventory_main(array $argv, string $moodleroot, string $pluginroot): int {
    $schema = [
        'tool' => 'mds_inventory',
        'version' => 1,
        'commands' => [
            'schema' => ['description' => 'Prints this document.', 'mutates' => false, 'options' => []],
            'scan' => ['description' => 'Lists the design system classes a Moodle core ships.', 'mutates' => false,
                'options' => ['moodle' => ['type' => 'path', 'default' => 'the Moodle root of this site'],
                    'fields' => ['type' => 'csv', 'enum' => ['class']], 'ndjson' => ['type' => 'bool']],
                'output' => ['ok' => 'bool', 'root' => 'string', 'sources' => 'object<string,int>', 'count' => 'int',
                    'classes' => 'list<{class: string}>']],
            'usage' => ['description' => 'Lists the design system classes the plugin uses, with where.',
                'mutates' => false, 'options' => ['fields' => ['type' => 'csv', 'enum' => ['class', 'files']],
                    'ndjson' => ['type' => 'bool']],
                'output' => ['ok' => 'bool', 'count' => 'int', 'classes' => 'list<{class: string, files: string[]}>']],
            'check' => ['description' => 'Fails (exit 1) when the plugin uses a class the inventory lacks.',
                'mutates' => false, 'options' => [
                    'moodle' => ['type' => 'path', 'description' => 'Scan this core (default: this site).'],
                    'inventory' => ['type' => 'path', 'description' => 'Or read this inventory file instead.']],
                'output' => ['ok' => 'bool', 'missing' => 'list<{class: string, files: string[]}>']],
            'write' => ['description' => 'Writes design-system-inventory/<branch>.txt next to this tool.',
                'mutates' => true, 'options' => [
                    'branch' => ['type' => 'string', 'pattern' => '^MOODLE_[0-9]+_STABLE$', 'required' => true],
                    'moodle' => ['type' => 'path'], 'dry-run' => ['type' => 'bool']],
                'output' => ['ok' => 'bool', 'file' => 'string', 'count' => 'int', 'written' => 'bool', 'changed' => 'bool']],
        ],
        'input' => 'Flags (--name=value), or a JSON object with --json=\'{...}\' or on stdin with --json=-.',
        'exit_codes' => ['0' => 'done', '1' => 'check failed', '2' => 'usage error'],
    ];

    try {
        [$command, $options] = cli_io::parse($argv);
        $command = $command === '' ? 'schema' : $command;
        if (!isset($schema['commands'][$command])) {
            throw new \InvalidArgumentException("Unknown command '{$command}'. Run 'schema'.");
        }
        $ndjson = !empty($options['ndjson']);
        $moodle = isset($options['moodle']) ? cli_io::path($options['moodle'], 'moodle') : $moodleroot;

        switch ($command) {
            case 'schema':
                echo cli_io::encode(['ok' => true] + $schema, null, false);
                return 0;

            case 'scan':
                $fields = cli_io::fields($options['fields'] ?? null, ['class']);
                $scan = mds_inventory::scan($moodle);
                $rows = cli_io::mask(array_map(fn($class) => ['class' => $class], $scan['classes']), $fields);
                echo cli_io::encode(['ok' => true, 'root' => $moodle, 'sources' => $scan['sources'],
                    'count' => count($rows), 'classes' => $rows], 'classes', $ndjson);
                return 0;

            case 'usage':
                $fields = cli_io::fields($options['fields'] ?? null, ['class', 'files']);
                $rows = [];
                foreach (mds_inventory::usage($pluginroot) as $class => $files) {
                    $rows[] = ['class' => $class, 'files' => $files];
                }
                echo cli_io::encode(['ok' => true, 'count' => count($rows),
                    'classes' => cli_io::mask($rows, $fields)], 'classes', $ndjson);
                return 0;

            case 'check':
                $inventory = isset($options['inventory'])
                    ? mds_inventory::read(cli_io::path($options['inventory'], 'inventory'))
                    : mds_inventory::scan($moodle)['classes'];
                $missing = [];
                foreach (mds_inventory::missing($inventory, mds_inventory::usage($pluginroot)) as $class => $files) {
                    $missing[] = ['class' => $class, 'files' => $files];
                }
                echo cli_io::encode(['ok' => !$missing, 'missing' => $missing], 'missing', $ndjson);
                return $missing ? 1 : 0;

            case 'write':
                $branch = (string)($options['branch'] ?? '');
                if (!preg_match('/^MOODLE_[0-9]+_STABLE$/', $branch)) {
                    throw new \InvalidArgumentException('--branch must be a MOODLE_<version>_STABLE branch name.');
                }
                $classes = mds_inventory::scan($moodle)['classes'];
                // Sandboxed: the tool writes into its own inventory directory only.
                $file = __DIR__ . '/design-system-inventory/' . $branch . '.txt';
                $content = mds_inventory::render($branch, $classes);
                $changed = !is_file($file) || file_get_contents($file) !== $content;
                $dryrun = !empty($options['dry-run']);
                if (!$dryrun && $changed) {
                    if (!is_dir(dirname($file))) {
                        mkdir(dirname($file), 0777, true);
                    }
                    file_put_contents($file, $content);
                }
                echo cli_io::encode(['ok' => true, 'file' => 'tests/tools/design-system-inventory/' . $branch . '.txt',
                    'count' => count($classes), 'written' => !$dryrun && $changed, 'changed' => $changed], null, false);
                return 0;
        }
    } catch (\InvalidArgumentException $e) {
        echo cli_io::encode(cli_io::error('invalid_input', $e->getMessage()), null, false);
        return 2;
    }
    return 2;
}
