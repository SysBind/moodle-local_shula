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
 * Pending-task de-duplication for the local_shula plugin.
 *
 * `task_adhoc.customdata` is a TEXT column, and Moodle's DML layer refuses to
 * compare one with an equality condition, since not every supported database
 * can: `$DB->record_exists('task_adhoc', ['customdata' => $json])` raises a
 * `dml_exception` rather than returning false. Every de-duplication
 * check in this plugin goes through here so the comparison is written the one
 * way that works on every supported database.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class task_dedupe
 *
 * Finds a pending adhoc task identical to one about to be queued.
 */
class task_dedupe {
    /**
     * How many characters of customdata the comparison covers.
     *
     * Moodle's sql_compare_text() needs a bound length. Every custom-data
     * payload this plugin queues is a handful of scalars, so 1024 covers them
     * whole; a longer payload would only ever produce a false positive on the
     * prefix, which costs a skipped duplicate rather than a lost task.
     */
    public const COMPARE_LENGTH = 1024;

    /** The condition core's own task selection uses for a task it will still run. */
    private const STILL_RUNS = '(attemptsavailable > 0 OR attemptsavailable IS NULL)';

    /**
     * Reports whether an identical task is already pending.
     *
     * Only a task that has not started and that Moodle will still run counts.
     *
     * A running task has already read the state it reports, so it covers
     * nothing that changes after it started; counting it lost every change
     * made while an identical task was being sent. Core clears the start time
     * of a task that failed and waits for its retry, so that one counts again.
     *
     * A task that has used up its attempts is never run again, but its row
     * stays until core's failed-task cleanup, four weeks later; counting it
     * would block every identical task for that long. Both conditions are the
     * ones core's own task selection uses.
     *
     * @param string $classname  The fully qualified task class name.
     * @param array  $customdata The custom data the task would carry.
     * @return bool True when an exact duplicate is queued, has not started and
     *              will still run.
     */
    public static function is_pending(string $classname, array $customdata): bool {
        global $DB;

        [$where, $params] = self::identical($classname, json_encode($customdata));
        return $DB->record_exists_select('task_adhoc', $where, $params);
    }

    /**
     * Reports whether an identical task queued after a given one is pending.
     *
     * The running task uses it to leave the work to that newer task, which
     * will read the same current state when it runs.
     *
     * @param string $classname  The fully qualified task class name.
     * @param string $customdata The custom data, as the queue stores it.
     * @param int    $id         The running task's id.
     * @return bool True when a newer exact duplicate is queued and will still run.
     */
    public static function newer_is_pending(string $classname, string $customdata, int $id): bool {
        global $DB;

        [$where, $params] = self::identical($classname, $customdata);
        $params['id'] = $id;
        return $DB->record_exists_select('task_adhoc', $where . ' AND id > :id', $params);
    }

    /**
     * Builds the condition for a pending task identical to one described.
     *
     * Through sql_compare_text(), because customdata is a TEXT column: an
     * equality condition on one raises dml_exception on some databases.
     *
     * @param string $classname The fully qualified task class name.
     * @param string $json      The custom data as JSON.
     * @return array The WHERE clause and its parameters.
     */
    private static function identical(string $classname, string $json): array {
        global $DB;

        $comparison = $DB->sql_compare_text('customdata', self::COMPARE_LENGTH)
            . ' = ' . $DB->sql_compare_text(':customdata', self::COMPARE_LENGTH);

        return [
            'classname = :classname AND ' . $comparison . ' AND timestarted IS NULL AND ' . self::STILL_RUNS,
            ['classname' => $classname, 'customdata' => $json],
        ];
    }
}
