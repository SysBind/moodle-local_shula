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
 * Tests for what the plugin registers with core: its hook callback, its
 * scheduled task and its event observers.
 *
 * The plugin renders nothing on Moodle's pages, so its one hook is the course
 * deletion notice. Its one scheduled task is the layout check, which makes no
 * request of its own.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

/**
 * Class registrations_test
 *
 * @group local_shula
 * @coversNothing
 */
final class registrations_test extends advanced_testcase {
    /**
     * The plugin's only hook callback is the course deletion notice.
     *
     * Read from core's hook manager, so it is what Moodle actually dispatches.
     *
     * @return void
     */
    public function test_the_only_hook_is_the_course_deletion_notice(): void {
        $ours = [];
        foreach (\core\hook\manager::get_instance()->get_all_callbacks() as $hook => $callbacks) {
            foreach ($callbacks as $callback) {
                if ($callback['component'] === 'local_shula') {
                    $ours[] = $hook . ' => ' . $callback['callback'];
                }
            }
        }

        $this->assertSame(
            ['core_course\hook\before_course_deleted => local_shula\hook\course_deletion::before_course_deleted'],
            $ours
        );
    }

    /**
     * The plugin's only scheduled task is the layout check, on every cron
     * run, and it holds up no other task.
     *
     * @return void
     */
    public function test_the_only_scheduled_task_is_the_layout_check(): void {
        $tasks = \core\task\manager::load_default_scheduled_tasks_for_component('local_shula');

        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertSame(\local_shula\task\check_layouts::class, get_class($task));
        $this->assertSame(
            ['*', '*', '*', '*', '*'],
            [$task->get_minute(), $task->get_hour(), $task->get_day(), $task->get_month(), $task->get_day_of_week()]
        );
        $this->assertFalse((bool)$task->get_disabled());

        // Core no longer runs blocking tasks and warns when asked whether a
        // task is one, so the registration itself is read.
        $tasks = null;
        include(\core_component::get_plugin_directory('local', 'shula') . '/db/tasks.php');
        $this->assertCount(1, $tasks);
        $this->assertSame(0, $tasks[0]['blocking']);
        $this->assertSame('local_shula\task\check_layouts', $tasks[0]['classname']);
    }

    /**
     * The plugin observes exactly these events, each with its own callback,
     * and none of them inside the transaction that raised it.
     *
     * No event reports a move of an activity, which is why the layout check
     * exists.
     *
     * @return void
     */
    public function test_the_observers_are_these(): void {
        $observers = null;
        include(\core_component::get_plugin_directory('local', 'shula') . '/db/events.php');

        $registered = [];
        foreach ($observers as $observer) {
            $this->assertSame(['eventname', 'callback', 'internal'], array_keys($observer));
            $this->assertFalse($observer['internal'], $observer['eventname']);
            $registered[$observer['eventname']] = $observer['callback'];
        }

        $this->assertCount(10, $observers);
        $this->assertSame([
            '\core\event\course_module_created'  => '\local_shula\observer::course_module_created',
            '\core\event\course_module_deleted'  => '\local_shula\observer::course_module_deleted',
            '\core\event\course_restored'        => '\local_shula\observer::course_restored',
            '\tool_recyclebin\event\course_bin_item_restored'
                => '\local_shula\observer::course_bin_item_restored',
            '\core\event\course_updated'         => '\local_shula\observer::course_updated',
            '\core\event\course_section_created' => '\local_shula\observer::course_section_created',
            '\core\event\course_section_updated' => '\local_shula\observer::course_section_updated',
            '\core\event\course_section_deleted' => '\local_shula\observer::course_section_deleted',
            '\core\event\course_module_updated'  => '\local_shula\observer::course_module_updated',
            '\core\event\course_deleted'         => '\local_shula\observer::course_deleted_cleanup',
        ], $registered);
    }
}
