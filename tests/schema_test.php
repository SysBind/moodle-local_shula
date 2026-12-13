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
 * Tests for the plugin's table, on a new site and on an upgraded one.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;

/**
 * Class schema_test
 *
 * @group local_shula
 * @covers \local_shula\service\course_registry
 * @covers ::xmldb_local_shula_upgrade
 */
final class schema_test extends advanced_testcase {
    /** @var int The plugin version before the layout columns. */
    private const VERSION_BEFORE = 2026110300;

    /** @var int The version the upgrade step that adds the columns records. A later release with no database change has no step. */
    private const VERSION_WITH_COLUMNS = 2026111700;

    /** @var string[] The layout columns, in the order the table holds them. */
    private const LAYOUT_COLUMNS = ['layoutrevision', 'layoutfingerprint'];

    /**
     * Loads the upgrade entry point before PHPUnit resolves coverage annotations.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        require_once(__DIR__ . '/../db/upgrade.php');
    }

    /**
     * A new site's table has both layout columns.
     *
     * The revision is a whole number like the table's other one, required and
     * 0 until the check has examined the course. The fingerprint is 64
     * characters, and empty until Shula has accepted a snapshot.
     *
     * @return void
     */
    public function test_a_new_site_has_both_layout_columns(): void {
        global $DB;

        $columns = $DB->get_columns(course_registry::TABLE, false);

        $this->assertArrayHasKey('layoutrevision', $columns);
        $revision = $columns['layoutrevision'];
        $this->assertSame('I', $revision->meta_type);
        $this->assertSame($columns['timecreated']->max_length, $revision->max_length);
        $this->assertTrue($revision->not_null);
        $this->assertTrue($revision->has_default);
        $this->assertEquals(0, $revision->default_value);

        $this->assertArrayHasKey('layoutfingerprint', $columns);
        $fingerprint = $columns['layoutfingerprint'];
        $this->assertSame('C', $fingerprint->meta_type);
        $this->assertEquals(64, $fingerprint->max_length);
        $this->assertFalse($fingerprint->not_null);
        $this->assertFalse($fingerprint->has_default);
    }

    /**
     * An upgraded site ends with the table a new site has, and its rows read
     * as courses the check has not examined.
     *
     * The table is put back as it was before the columns existed, with one
     * course in it, and the upgrade is run from that version.
     *
     * @return void
     */
    public function test_an_upgraded_site_has_the_same_table(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once(\core_component::get_plugin_directory('local', 'shula') . '/db/upgrade.php');

        $this->resetAfterTest();
        // The upgrade changes the table, which a transaction cannot wrap on
        // every supported database.
        $this->preventResetByRollback();

        $dbman = $DB->get_manager();
        $table = new \xmldb_table(course_registry::TABLE);
        $installed = self::layout_columns();
        $version = get_config('local_shula', 'version');
        $course = $this->getDataGenerator()->create_course();

        $dropped = [];
        try {
            foreach (array_reverse(self::LAYOUT_COLUMNS) as $name) {
                if ($dbman->field_exists($table, new \xmldb_field($name))) {
                    $dbman->drop_field($table, new \xmldb_field($name));
                    $dropped[] = $name;
                }
            }
            $DB->insert_record(course_registry::TABLE, (object)['courseid' => $course->id, 'timecreated' => 1700000000]);
            set_config('version', self::VERSION_BEFORE, 'local_shula');

            $this->assertTrue(xmldb_local_shula_upgrade(self::VERSION_BEFORE));

            $this->assertEquals($installed, self::layout_columns());
            $this->assertCount(2, self::layout_columns());
            $schemaerrors = $dbman->check_database_schema($dbman->get_install_xml_schema());
            $this->assertArrayNotHasKey(course_registry::TABLE, $schemaerrors);

            $row = $DB->get_record(course_registry::TABLE, ['courseid' => $course->id], '*', MUST_EXIST);
            $this->assertEquals(0, $row->layoutrevision);
            $this->assertNull($row->layoutfingerprint);
            $this->assertEquals(1700000000, $row->timecreated);
            $this->assertEquals(self::VERSION_WITH_COLUMNS, get_config('local_shula', 'version'));
        } finally {
            // Leave the test site as it was, whatever happened above.
            foreach (array_reverse($dropped) as $name) {
                if (!$dbman->field_exists($table, new \xmldb_field($name))) {
                    $dbman->add_field($table, self::layout_field($name));
                }
            }
            set_config('version', $version, 'local_shula');
            unset_config('upgraderunning');
        }
    }

    /**
     * An upgrade starting from version 0 walks every historical step and ends
     * with the installed schema, legacy tables/settings/tasks removed.
     *
     * @return void
     */
    public function test_an_upgrade_from_version_zero_reaches_the_installed_schema(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once(\core_component::get_plugin_directory('local', 'shula') . '/db/upgrade.php');

        $this->resetAfterTest();
        // The upgrade drops and creates tables, which a transaction cannot wrap
        // on every supported database.
        $this->preventResetByRollback();

        $dbman = $DB->get_manager();
        $coursetable = new \xmldb_table(course_registry::TABLE);
        $installed = self::layout_columns();
        $version = get_config('local_shula', 'version');

        try {
            foreach (['local_shula_pub_binding', 'local_shula_pub_state'] as $legacy) {
                $legacytable = new \xmldb_table($legacy);
                if ($dbman->table_exists($legacytable)) {
                    $dbman->drop_table($legacytable);
                }
            }
            if ($dbman->table_exists($coursetable)) {
                $dbman->drop_table($coursetable);
            }

            set_config('drawer_mode', 'open', 'local_shula');
            set_config('shula_manifest_endpoint', 'https://shula.example.com/manifest', 'local_shula');
            $DB->insert_record('task_adhoc', (object)[
                'component'   => 'local_shula',
                'classname'   => '\\local_shula\\task\\publish_course',
                'nextruntime' => time(),
                'timecreated' => time(),
            ]);
            set_config('version', 0, 'local_shula');

            $this->assertTrue(xmldb_local_shula_upgrade(0));

            $this->assertFalse($dbman->table_exists(new \xmldb_table('local_shula_pub_state')));
            $this->assertFalse($dbman->table_exists(new \xmldb_table('local_shula_pub_binding')));
            $this->assertTrue($dbman->table_exists($coursetable));
            $this->assertEquals($installed, self::layout_columns());
            $schemaerrors = $dbman->check_database_schema($dbman->get_install_xml_schema());
            $this->assertArrayNotHasKey(course_registry::TABLE, $schemaerrors);
            $this->assertFalse(get_config('local_shula', 'drawer_mode'));
            $this->assertFalse(get_config('local_shula', 'shula_manifest_endpoint'));
            $this->assertFalse($DB->record_exists('task_adhoc', ['classname' => '\\local_shula\\task\\publish_course']));
            $this->assertEquals(self::VERSION_WITH_COLUMNS, get_config('local_shula', 'version'));
        } finally {
            foreach (['local_shula_pub_binding', 'local_shula_pub_state'] as $legacy) {
                $legacytable = new \xmldb_table($legacy);
                if ($dbman->table_exists($legacytable)) {
                    $dbman->drop_table($legacytable);
                }
            }
            if (!$dbman->table_exists($coursetable)) {
                $dbman->install_one_table_from_xmldb_file(
                    \core_component::get_plugin_directory('local', 'shula') . '/db/install.xml',
                    course_registry::TABLE
                );
            }
            set_config('version', $version, 'local_shula');
            unset_config('upgraderunning');
        }
    }

    /**
     * A course is remembered as one the check has not examined and Shula has
     * accepted no snapshot for.
     *
     * @return void
     */
    public function test_a_remembered_course_starts_unexamined(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        course_registry::remember((int)$course->id);

        $row = $DB->get_record(course_registry::TABLE, ['courseid' => $course->id], '*', MUST_EXIST);
        $this->assertTrue(property_exists($row, 'layoutrevision'), 'The row has no layoutrevision.');
        $this->assertEquals(0, $row->layoutrevision);
        $this->assertTrue(property_exists($row, 'layoutfingerprint'), 'The row has no layoutfingerprint.');
        $this->assertNull($row->layoutfingerprint);
    }

    /**
     * Each layout column is written for its own course, and neither write
     * touches the other column.
     *
     * @return void
     */
    public function test_each_layout_column_is_written_alone(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        course_registry::remember((int)$course->id);
        course_registry::remember((int)$other->id);
        $fingerprint = hash('sha256', 'a layout');

        course_registry::set_layout_revision((int)$course->id, 1794933242);
        $row = $DB->get_record(course_registry::TABLE, ['courseid' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(1794933242, $row->layoutrevision ?? null);
        $this->assertNull($row->layoutfingerprint ?? null);

        course_registry::set_layout_fingerprint((int)$course->id, $fingerprint);
        $row = $DB->get_record(course_registry::TABLE, ['courseid' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(1794933242, $row->layoutrevision ?? null);
        $this->assertSame($fingerprint, $row->layoutfingerprint ?? null);

        $untouched = $DB->get_record(course_registry::TABLE, ['courseid' => $other->id], '*', MUST_EXIST);
        $this->assertEquals(0, $untouched->layoutrevision ?? null);
        $this->assertNull($untouched->layoutfingerprint ?? null);

        // Forgetting a course takes its layout state with its row.
        course_registry::forget((int)$course->id);
        $this->assertFalse($DB->record_exists(course_registry::TABLE, ['courseid' => $course->id]));
    }

    /**
     * Reads the layout columns as the database describes them.
     *
     * @return array[] Type, length, nullability and default by column name.
     */
    private static function layout_columns(): array {
        global $DB;

        $described = [];
        foreach ($DB->get_columns(course_registry::TABLE, false) as $name => $column) {
            if (in_array($name, self::LAYOUT_COLUMNS, true)) {
                $described[$name] = [
                    'type'    => $column->meta_type,
                    'length'  => (int)$column->max_length,
                    'notnull' => (bool)$column->not_null,
                    'default' => $column->has_default ? (string)$column->default_value : null,
                ];
            }
        }
        return $described;
    }

    /**
     * Defines a layout column, to put the test site back as it was.
     *
     * @param string $name The column name.
     * @return \xmldb_field The column.
     */
    private static function layout_field(string $name): \xmldb_field {
        if ($name === 'layoutrevision') {
            return new \xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        }
        return new \xmldb_field($name, XMLDB_TYPE_CHAR, '64', null, null, null, null, 'layoutrevision');
    }
}
