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
 * Restore hook of the local_shula plugin.
 *
 * @package    local_shula
 * @category   backup
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Tells Shula about the activities a restore adds to a Shula course.
 *
 * A restore inserts activities without firing course_module_created, and
 * course_restored fires for whole-course restores only, so no event tells
 * Shula about an activity restored from a backup file. Core calls
 * after_restore_module() once for each activity a restore adds, after the
 * whole restore has run, whether the restore runs at once or asynchronously
 * in cron.
 */
class restore_local_shula_plugin extends restore_local_plugin {
    /** @var string|null The restore that $synced describes. */
    private static ?string $restoreid = null;

    /**
     * @var array What the current restore found for each course it added to,
     *            keyed by course id: true once a bulk sync is queued or
     *            pending, false while the course did not use Shula. Cleared
     *            when another restore starts, so it never outgrows one restore
     *            however long the PHP process lives.
     */
    private static array $synced = [];

    /**
     * Declares the plugin's path at the activity level.
     *
     * The plugin backs nothing up, so no backup holds this path. Core calls
     * after_restore_module() only on a plugin that declared a path at the
     * activity level, so it is declared all the same.
     *
     * @return restore_path_element[] The path.
     */
    protected function define_module_plugin_structure() {
        return [new restore_path_element('local_shula_module', $this->get_pathfor('/local_shula_module'))];
    }

    /**
     * Processes data under the plugin's path, which no backup holds.
     *
     * @param array|object $data The element's data.
     * @return void
     */
    public function process_local_shula_module($data) {
        // The plugin backs nothing up, so there is nothing to restore.
    }

    /**
     * Queues one bulk sync of the course an activity was restored into.
     *
     * A whole-course restore is left to course_restored, which queues its own
     * bulk sync. So is Duplicate, an import-mode backup and restore of one
     * activity, to the course_module_created that core fires for the copy; an
     * import-mode backup is never written to a file, so its mode marks it.
     *
     * Core calls this once per restored activity. Each restore checks a course
     * once; it checks again only for a restored External tool activity, which
     * may be the one that makes the course use Shula.
     *
     * @return void
     */
    protected function after_restore_module() {
        $info = $this->task->get_info();
        if ($info->type === backup::TYPE_1COURSE || (int)$info->mode === backup::MODE_IMPORT) {
            return;
        }

        $restoreid = (string)$this->task->get_restoreid();
        if ($restoreid !== self::$restoreid) {
            self::$restoreid = $restoreid;
            self::$synced = [];
        }

        $courseid = (int)$this->task->get_courseid();
        $state = self::$synced[$courseid] ?? null;
        if ($state === true || ($state === false && $this->task->get_modulename() !== 'lti')) {
            return;
        }
        self::$synced[$courseid] = \local_shula\observer::sync_restored_course($courseid);
    }
}
