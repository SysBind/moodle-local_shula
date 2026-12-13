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
 * Upgrade steps for the local_shula plugin.
 *
 * install.xml only runs on a fresh install; an existing site reaches the same
 * schema through these steps, so the two paths must agree exactly. An upgrade
 * that drifts from install.xml produces a site whose schema depends on when the
 * plugin was first installed. A site older than 1.3.0 passes through
 * 2026090301, which created the publication tables, and 2026110202, which
 * drops them again.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/upgradelib.php');

/**
 * Applies the plugin's schema upgrades.
 *
 * @param int $oldversion The currently installed plugin version.
 * @return bool Always true; a failure raises instead.
 */
function xmldb_local_shula_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026090301) {
        // Course publication state.
        $table = new xmldb_table('local_shula_pub_state');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('manifestversion', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('appliedrevision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('sectionname', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('gatebodyhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('lastappliedat', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Artifact and module bindings.
        $table = new xmldb_table('local_shula_pub_binding');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('bindingkey', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('bindingtype', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('bookslug', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('instanceid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('chapterid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('idnumber', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('title', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contentfingerprint', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('bodyhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('ordinal', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('parentkey', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('courseidbindingkey', XMLDB_KEY_UNIQUE, ['courseid', 'bindingkey']);
        $table->add_index('courseidcmid', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'cmid']);
        $table->add_index('courseidchapterid', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'chapterid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026090301, 'local', 'shula');
    }

    if ($oldversion < 2026110200) {
        // The courses Shula has accepted data for. Read when a course is
        // deleted, so the deletion notice reaches Shula for these courses and
        // no others.
        $table = new xmldb_table('local_shula_course');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026110200, 'local', 'shula');
    }

    if ($oldversion < 2026110201) {
        // The chat drawer is gone, and its setting with it.
        unset_config('drawer_mode', 'local_shula');

        upgrade_plugin_savepoint(true, 2026110201, 'local', 'shula');
    }

    if ($oldversion < 2026110202) {
        // Publication is gone. The modules it published stay in their courses
        // as ordinary activities, so first lift the prohibitions it put on
        // them: nothing else ever would.
        local_shula_release_published_modules();

        // Its two tables and its setting go.
        foreach (['local_shula_pub_binding', 'local_shula_pub_state'] as $tablename) {
            $table = new xmldb_table($tablename);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
        unset_config('shula_manifest_endpoint', 'local_shula');

        // Queued publication tasks can never run again, and core never removes
        // a task whose class is gone: it skips it on every cron run. The
        // scheduled dispatcher needs no step, since core drops a scheduled task
        // the plugin no longer defines.
        $DB->delete_records('task_adhoc', ['classname' => '\\local_shula\\task\\publish_course']);

        upgrade_plugin_savepoint(true, 2026110202, 'local', 'shula');
    }

    if ($oldversion < 2026111700) {
        // What the layout check knows about each course: the cache revision
        // it last examined, and the fingerprint of the last snapshot Shula
        // accepted. Existing rows start as courses it has not examined.
        $table = new xmldb_table('local_shula_course');

        $field = new xmldb_field('layoutrevision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('layoutfingerprint', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'layoutrevision');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026111700, 'local', 'shula');
    }

    return true;
}
