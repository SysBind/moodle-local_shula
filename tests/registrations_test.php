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
 * Tests for what the plugin registers with core.
 *
 * The chat drawer is gone (decision D3, 2026-11-02): its Live mode framed a
 * page that throws outside preview mode, and the plugin renders nothing on
 * Moodle's pages any more. The one hook left is the course deletion notice
 * . Publication is gone too, and with it the scheduled task
 * that polled Shula every minute for each course.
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
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class registrations_test extends advanced_testcase {
    /**
     * The plugin's hook callbacks are the course deletion notice and the four
     * steps of the course settings form.
     *
     * Read from core's hook manager, so it is what Moodle actually dispatches.
     *
     * @return void
     */
    public function test_the_hooks_are_the_deletion_notice_and_the_course_form(): void {
        $ours = [];
        foreach (\core\hook\manager::get_instance()->get_all_callbacks() as $hook => $callbacks) {
            foreach ($callbacks as $callback) {
                if ($callback['component'] === 'local_shula') {
                    $ours[] = $hook . ' => ' . $callback['callback'];
                }
            }
        }

        $this->assertEqualsCanonicalizing(
            [
                'core_course\hook\before_course_deleted => local_shula\hook\course_deletion::before_course_deleted',
                'core_course\hook\after_form_definition => local_shula\hook\course_form::after_form_definition',
                'core_course\hook\after_form_definition_after_data => ' .
                    'local_shula\hook\course_form::after_form_definition_after_data',
                'core_course\hook\after_form_validation => local_shula\hook\course_form::after_form_validation',
                'core_course\hook\after_form_submission => local_shula\hook\course_form::after_form_submission',
            ],
            $ours
        );
    }

    /**
     * The plugin schedules nothing.
     *
     * Its one scheduled task polled Shula for each course's publication manifest
     * every minute.
     *
     * @return void
     */
    public function test_the_plugin_schedules_nothing(): void {
        $this->assertSame([], \core\task\manager::load_default_scheduled_tasks_for_component('local_shula'));
    }
}
