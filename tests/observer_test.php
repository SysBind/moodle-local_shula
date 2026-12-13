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
 * Tests for the observer's check that a course uses Shula, and for the notice
 * it queues when a course stops using it.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use ReflectionMethod;

/**
 * Tests for the observer's check that a course uses Shula, and for the notice
 * it queues when a course stops using it.
 *
 * @group local_shula
 * @covers \local_shula\observer
 */
final class observer_test extends advanced_testcase {
    /**
     * The answer for a course follows the database within one request.
     *
     * The observer used to keep its first answer for the rest of the request.
     * A cron process runs many tasks as one request, so a course that started
     * to use Shula in another process stayed "not Shula" there, and its
     * changes went unreported. The tool is added here as another process adds
     * it: no event reaches the observer.
     *
     * @return void
     */
    public function test_active_check_follows_the_database_within_a_request(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');

        $method = new ReflectionMethod(\local_shula\observer::class, 'is_shula_active_in_course');

        $this->assertFalse($method->invoke(null, $course->id));

        $DB->insert_record('lti', (object)[
            'course'  => $course->id,
            'name'    => 'Shula',
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        $this->assertTrue($method->invoke(null, $course->id), 'The tool was added after the first answer.');

        $DB->delete_records('lti', ['course' => $course->id]);
        $this->assertFalse($method->invoke(null, $course->id), 'The tool was removed after the second answer.');
    }

    /**
     * A stored value that is not a host matches nothing, even in a course whose
     * tool is on the host it names.
     *
     * The settings page refuses such a value; this is one stored from the
     * command line, or left by plugin 1.4, which matched it as a fragment of
     * the tool's URL.
     *
     * @return void
     */
    public function test_a_stored_value_that_is_not_a_host_matches_nothing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);

        $method = new ReflectionMethod(\local_shula\observer::class, 'is_shula_active_in_course');

        foreach (['%', 'https://shula-ai.com', 'shula-ai.com/lti'] as $stored) {
            set_config('shula_lti_identifier', $stored, 'local_shula');
            $this->assertFalse($method->invoke(null, (int)$course->id), $stored);
        }

        // The host itself still matches.
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $this->assertTrue($method->invoke(null, $course->id));
    }

    /**
     * Deleting a course's last Shula tool queues one tool check. The task
     * decides when it runs whether the course stopped using Shula, and then
     * sends the notice.
     *
     * @return void
     */
    public function test_deleting_the_last_shula_tool_queues_one_check(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $this->resetAfterTest();
        // Moodle defers non-internal event observers until the surrounding
        // database transaction commits, and PHPUnit wraps each test in one.
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('shula_institution_id', 'inst-uuid', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
        $course = $this->getDataGenerator()->create_course();
        \local_shula\service\course_registry::remember((int)$course->id);
        $tool = $this->getDataGenerator()->create_module('lti', [
            'course'  => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        $DB->delete_records('task_adhoc');

        course_delete_module($tool->cmid);

        $queued = [];
        foreach ($DB->get_records('task_adhoc', ['classname' => '\\local_shula\\task\\send_webhook'], 'id') as $row) {
            $queued[] = json_decode($row->customdata, true);
        }
        $this->assertSame([[
            'event_type' => 'lti_tool_check',
            'courseid'   => (int)$course->id,
            'cmid'       => (int)$tool->cmid,
            'modname'    => 'lti',
        ]], $queued);
    }

    /**
     * The module and course checks answer false for what they cannot look
     * up: no module id, no course id, no tool host, and a deletion event read
     * back from the log, which carries no snapshot.
     *
     * @return void
     */
    public function test_the_checks_answer_false_for_what_they_cannot_look_up(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        $active = new ReflectionMethod(\local_shula\observer::class, 'is_shula_active_in_course');
        $managed = new ReflectionMethod(\local_shula\observer::class, 'is_shula_managed_module');
        $wasmanaged = new ReflectionMethod(\local_shula\observer::class, 'was_shula_managed_module');

        $this->assertFalse($managed->invoke(null, 0));

        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $this->assertTrue($active->invoke(null, (int)$course->id));
        $this->assertFalse($active->invoke(null, 0));
        set_config('shula_lti_identifier', '', 'local_shula');
        $this->assertFalse($active->invoke(null, (int)$course->id));

        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $sink = $this->redirectEvents();
        course_delete_module((int)$page->cmid);
        $isdeletion = fn($event) => $event instanceof \core\event\course_module_deleted;
        $deleted = array_values(array_filter($sink->get_events(), $isdeletion));
        $sink->close();
        $this->assertCount(1, $deleted);
        $restored = \core\event\course_module_deleted::restore($deleted[0]->get_data(), []);
        $this->assertFalse($wasmanaged->invoke(null, $restored));
    }
}
