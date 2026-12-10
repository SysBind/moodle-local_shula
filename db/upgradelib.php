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
 * Helpers for the local_shula upgrade steps.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Lifts the prohibitions Shula's publication put on the modules it published.
 *
 * Publication (plugin 1.3 and 1.4) prohibited every role holding its
 * capabilities from editing the books and page it published, in each module's
 * own context. The modules stay when publication goes, so the prohibitions go
 * first: nothing but the plugin would ever lift them.
 *
 * Only what publication set is removed: a prohibition on one of its two
 * capabilities, in the context of a module carrying the reserved idnumber
 * prefix. Both are frozen here rather than read from code, because an upgrade
 * step must not depend on a class the same release deletes.
 *
 * @return int How many overrides were removed.
 */
function local_shula_release_published_modules(): int {
    global $DB;

    [$capabilitysql, $params] = $DB->get_in_or_equal(
        ['mod/book:edit', 'moodle/course:manageactivities'],
        SQL_PARAMS_NAMED,
        'capability'
    );
    $params['contextlevel'] = CONTEXT_MODULE;
    $params['permission'] = CAP_PROHIBIT;
    $params['prefix'] = $DB->sql_like_escape('shula:') . '%';
    $publishedmodule = $DB->sql_like('cm.idnumber', ':prefix');

    $overrides = $DB->get_records_sql(
        "SELECT rc.id, rc.capability, rc.roleid, rc.contextid
           FROM {role_capabilities} rc
           JOIN {context} ctx ON ctx.id = rc.contextid AND ctx.contextlevel = :contextlevel
           JOIN {course_modules} cm ON cm.id = ctx.instanceid
          WHERE rc.permission = :permission
            AND rc.capability {$capabilitysql}
            AND {$publishedmodule}",
        $params
    );

    foreach ($overrides as $override) {
        unassign_capability($override->capability, $override->roleid, $override->contextid);
    }
    return count($overrides);
}
