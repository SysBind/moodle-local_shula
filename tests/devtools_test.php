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
 * Tests for the developer tools in tests/tools.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\devtools\cli_io;
use local_shula\devtools\coverage_gate;
use local_shula\devtools\mds_inventory;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/tools/lib/cli_io.php');
require_once(__DIR__ . '/tools/lib/mds_inventory.php');
require_once(__DIR__ . '/tools/lib/coverage_gate.php');

/**
 * Class devtools_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(cli_io::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(mds_inventory::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(coverage_gate::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class devtools_test extends advanced_testcase {
    /**
     * Flags, a JSON payload and stdin all give options; flags win.
     *
     * @return void
     */
    public function test_the_input(): void {
        $this->assertSame(['scan', ['fields' => 'class', 'ndjson' => true]], cli_io::parse(['scan', '--fields=class', '--ndjson']));
        $this->assertSame(
            ['check', ['clover' => 'b.xml']],
            cli_io::parse(['--json={"command":"check","clover":"a.xml"}', '--clover=b.xml'])
        );
        $this->assertSame(['usage', []], cli_io::parse(['--json=-'], fn() => '{"command":"usage"}'));
    }

    /**
     * Malformed input is refused.
     *
     * @return void
     */
    public function test_malformed_input_is_refused(): void {
        foreach ([['a', 'b'], ['--json=[1]'], ['--json=nope'], ['Scan'], ['--Bad=1']] as $argv) {
            try {
                cli_io::parse($argv);
                $this->fail('Accepted: ' . implode(' ', $argv));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /**
     * Paths an agent could have hallucinated are refused.
     *
     * @return void
     */
    public function test_unsafe_paths_are_refused(): void {
        $this->assertSame('/tmp/clover.xml', cli_io::path('/tmp/clover.xml', 'clover'));
        foreach (['', '../etc/passwd', 'a/../b', "a\nb", 'a%2e%2e', 'a?b=1', 'a#b', 5] as $path) {
            try {
                cli_io::path($path, 'clover');
                $this->fail('Accepted: ' . json_encode($path));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('--clover', $e->getMessage());
            }
        }
    }

    /**
     * Field masks, NDJSON and errors.
     *
     * @return void
     */
    public function test_the_output(): void {
        $this->assertNull(cli_io::fields(null, ['a']));
        $this->assertSame(['a'], cli_io::fields('a', ['a', 'b']));
        $this->assertSame([['a' => 1]], cli_io::mask([['a' => 1, 'b' => 2]], ['a']));
        $this->assertSame([['a' => 1, 'b' => 2]], cli_io::mask([['a' => 1, 'b' => 2]], null));
        try {
            cli_io::fields('c', ['a']);
            $this->fail('Accepted an unknown field.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown field', $e->getMessage());
        }

        $ndjson = cli_io::encode(['ok' => true, 'rows' => [['a' => 1], ['a' => 2]]], 'rows', true);
        $this->assertSame(
            "{\"type\":\"item\",\"item\":{\"a\":1}}\n{\"type\":\"item\",\"item\":{\"a\":2}}\n{\"type\":\"summary\",\"ok\":true}\n",
            $ndjson
        );
        $this->assertSame(['ok' => true], json_decode(cli_io::encode(['ok' => true], null, true), true));
        $this->assertSame(
            ['ok' => false, 'error' => ['code' => 'x', 'message' => 'ab']],
            cli_io::error('x', "a\x1bb")
        );
    }

    /**
     * The inventory reads definitions from the theme, the bundle and core
     * templates, and the usage check finds what is missing.
     *
     * @return void
     */
    public function test_the_inventory(): void {
        $root = make_request_directory();
        mkdir($root . '/public/theme/boost/scss', 0777, true);
        mkdir($root . '/lib/bundles/design-system/js', 0777, true);
        mkdir($root . '/public/lib/templates', 0777, true);
        file_put_contents($root . '/public/version.php', '<?php');
        file_put_contents($root . '/public/theme/boost/scss/nav.scss', '.mds-nav-pill { } .other { }');
        file_put_contents($root . '/lib/bundles/design-system/js/index.css', '.mds-badge, .mds-badge--success { }');
        file_put_contents($root . '/public/lib/templates/x.mustache', '<b class="mds-switch mds-x--{{type}}"></b>');

        $scan = mds_inventory::scan($root);
        $this->assertSame(['mds-badge', 'mds-badge--success', 'mds-nav-pill', 'mds-switch'], $scan['classes']);
        $this->assertSame(['theme_boost_scss' => 1, 'design_system_bundle' => 2, 'core_templates' => 1], $scan['sources']);

        $plugin = make_request_directory();
        mkdir($plugin . '/templates');
        mkdir($plugin . '/classes');
        file_put_contents($plugin . '/templates/a.mustache', '<span class="mds-badge mds-badge--danger"></span>');
        file_put_contents($plugin . '/classes/a.php', "<?php \$c = 'mds-badge';");
        file_put_contents($plugin . '/index.php', "<?php \$c = 'mds-switch';");
        $usage = mds_inventory::usage($plugin);
        $this->assertSame([
            'mds-badge' => ['classes/a.php', 'templates/a.mustache'],
            'mds-badge--danger' => ['templates/a.mustache'],
            'mds-switch' => ['index.php'],
        ], $usage);
        $this->assertSame(['mds-badge--danger' => ['templates/a.mustache']], mds_inventory::missing($scan['classes'], $usage));

        $file = $plugin . '/MOODLE_503_STABLE.txt';
        file_put_contents($file, mds_inventory::render('MOODLE_503_STABLE', $scan['classes']));
        $this->assertSame($scan['classes'], mds_inventory::read($file));
    }

    /**
     * A directory that is not a Moodle root, and a missing inventory, are refused.
     *
     * @return void
     */
    public function test_the_inventory_refuses_bad_input(): void {
        try {
            mds_inventory::scan(make_request_directory());
            $this->fail('Scanned a directory that is not Moodle.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Not a Moodle root', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        mds_inventory::read('/nonexistent/inventory.txt');
    }

    /**
     * The committed inventory covers what the plugin uses.
     *
     * @return void
     */
    public function test_the_plugin_uses_only_listed_classes(): void {
        $inventory = mds_inventory::read(__DIR__ . '/tools/design-system-inventory/MOODLE_503_STABLE.txt');
        $this->assertSame([], mds_inventory::missing($inventory, mds_inventory::usage(dirname(__DIR__))));
    }

    /**
     * The gate measures each listed file from its class declaration on.
     *
     * @return void
     */
    public function test_the_coverage_gate(): void {
        $dir = make_request_directory();
        mkdir($dir . '/plugin/classes', 0777, true);
        file_put_contents($dir . '/plugin/classes/a.php', "<?php\nrequire_once('x');\nclass a {\n    function f() {\n"
            . "        return 1;\n    }\n}\n");
        file_put_contents($dir . '/clover.xml', '<?xml version="1.0"?><coverage><project>'
            . '<file name="/somewhere/plugin/classes/a.php"><line num="2" type="stmt" count="0"/>'
            . '<line num="5" type="stmt" count="1"/><line num="4" type="method" count="1"/></file>'
            . '<file name="/somewhere/plugin/classes/b.php"><line num="1" type="stmt" count="0"/>'
            . '<line num="2" type="stmt" count="1"/></file>'
            . '</project></coverage>');

        $result = coverage_gate::evaluate(
            $dir . '/clover.xml',
            $dir . '/plugin',
            ['classes/a.php', 'classes/b.php', 'classes/c.php'],
            100
        );
        $this->assertFalse($result['ok']);
        $this->assertSame(['file' => 'classes/a.php', 'statements' => 1, 'covered' => 1, 'percent' => 100.0,
            'missed' => [], 'ok' => true], $result['files'][0]);
        $this->assertSame([1], $result['files'][1]['missed']);
        $this->assertSame(50.0, $result['files'][1]['percent']);
        $this->assertSame('not in the report', $result['files'][2]['reason']);

        $this->assertTrue(coverage_gate::evaluate($dir . '/clover.xml', $dir . '/plugin', ['classes/b.php'], 50)['ok']);
    }

    /**
     * The gate's configuration is read and checked.
     *
     * @return void
     */
    public function test_the_gate_configuration(): void {
        $config = coverage_gate::config(__DIR__ . '/tools/coverage-gate.json');
        $this->assertSame(100.0, $config['threshold']);
        $this->assertContains('classes/service/category_state.php', $config['files']);
        foreach ($config['files'] as $file) {
            $this->assertFileExists(dirname(__DIR__) . '/' . $file);
        }

        $dir = make_request_directory();
        file_put_contents($dir . '/bad.json', '{"files": "all"}');
        try {
            coverage_gate::config($dir . '/bad.json');
            $this->fail('Accepted a malformed configuration.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('"files" list', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        coverage_gate::evaluate($dir . '/missing.xml', $dir, [], 100);
    }
}
