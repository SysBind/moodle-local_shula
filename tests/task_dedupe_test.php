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
 * Tests for pending-task de-duplication.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\task_dedupe;

/**
 * Class task_dedupe_test
 *
 * @group local_shula
 * @covers \local_shula\service\task_dedupe
 * @covers \local_shula\observer
 */
final class task_dedupe_test extends advanced_testcase {
    /** @var string The task class the tests queue. */
    private const CLASSNAME = '\\local_shula\\task\\send_webhook';

    /** @var array The custom data every identical task carries. */
    private const CUSTOMDATA = ['event_type' => 'file_updated', 'cmid' => 7, 'courseid' => 3, 'modname' => 'page'];

    /**
     * Resets the database after each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * An identical task Moodle will still run is pending, failed attempts and all.
     *
     * @dataProvider live_attempts_provider
     * @param int|null $attemptsavailable The task's remaining attempts.
     * @return void
     */
    public function test_a_task_moodle_will_still_run_is_pending(?int $attemptsavailable): void {
        $this->queue_identical_task($attemptsavailable);

        $this->assertTrue(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * Remaining-attempt counts Moodle still runs a task with.
     *
     * @return array Remaining attempts by case name.
     */
    public static function live_attempts_provider(): array {
        return [
            'fresh'               => [12],
            'after some failures' => [3],
            'no attempt count'    => [null],
        ];
    }

    /**
     * A task Moodle has given up on is not pending.
     *
     * Moodle never runs a task with no attempts left, but keeps its row for
     * four weeks. Counting that row as pending made every identical task a
     * duplicate of a dead one, so nothing new was queued for four weeks.
     *
     * @return void
     */
    public function test_an_exhausted_task_is_not_pending(): void {
        $this->queue_identical_task(0);

        $this->assertFalse(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * A task that is already running is not pending.
     *
     * It has read the state it reports, so a change made after it started is
     * not in what it sends.
     *
     * @return void
     */
    public function test_a_running_task_is_not_pending(): void {
        global $DB;

        $id = $this->queue_identical_task(12);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $id]);

        $this->assertFalse(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * A task that failed and waits for its retry is pending again.
     *
     * The task goes through core's own calls, as cron makes them: core clears
     * the start time of a failed task, and the retry will read the state anew.
     *
     * @return void
     */
    public function test_a_failed_task_waiting_for_its_retry_is_pending(): void {
        $this->queue_identical_task(12);

        $task = \core\task\manager::get_next_adhoc_task(time() + 5);
        $this->assertInstanceOf(\local_shula\task\send_webhook::class, $task);
        \core\task\manager::adhoc_task_starting($task);
        $whilerunning = task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA);
        \core\task\manager::adhoc_task_failed($task);

        $this->assertFalse($whilerunning, 'A started task is not pending.');
        $this->assertTrue(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * An edit made while an identical task is being sent queues a new task.
     *
     * The running task read the activity before the edit. Counting it as
     * pending queued nothing for the edit, and nothing was left to send it
     * once the running task completed.
     *
     * @return void
     */
    public function test_an_edit_during_a_running_identical_task_is_queued(): void {
        global $DB;

        // Moodle defers non-internal event observers until the surrounding
        // database transaction commits, and PHPUnit wraps each test in one.
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('shula_institution_id', 'inst-uuid', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course'  => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('page', $page->cmid, 0, false, MUST_EXIST);
        $DB->delete_records('task_adhoc');

        // The first edit queues one task, and a second edit before cron runs
        // is covered by it.
        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::CLASSNAME]));

        // Cron starts the task, as core\cron does: fetch it, then mark it started.
        $running = \core\task\manager::get_next_adhoc_task(time() + 5);
        $this->assertInstanceOf(\local_shula\task\send_webhook::class, $running);
        try {
            \core\task\manager::adhoc_task_starting($running);

            // An edit arrives while the task is being sent.
            \core\event\course_module_updated::create_from_cm($cm)->trigger();
        } finally {
            // The task completes: core deletes its row and releases its locks.
            \core\task\manager::adhoc_task_complete($running);
        }

        $left = $DB->get_records('task_adhoc', ['classname' => self::CLASSNAME]);
        $this->assertCount(1, $left, 'One task must be left to send the edit.');
        $this->assertNull(reset($left)->timestarted);
        $this->assertNotEquals($running->get_id(), reset($left)->id);
    }

    /**
     * Nothing queued, nothing pending.
     *
     * @return void
     */
    public function test_no_task_is_not_pending(): void {
        $this->assertFalse(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * A task that has started covers nothing queued after it.
     *
     * @return void
     */
    public function test_a_started_task_is_not_pending(): void {
        global $DB;
        $id = $this->queue_identical_task(12);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $id]);

        $this->assertFalse(task_dedupe::is_pending(self::CLASSNAME, self::CUSTOMDATA));
    }

    /**
     * Only an identical task queued after the running one supersedes it.
     *
     * @return void
     */
    public function test_only_a_newer_identical_task_supersedes(): void {
        global $DB;
        $json = json_encode(self::CUSTOMDATA);
        $first = $this->queue_identical_task(12);

        $this->assertFalse(task_dedupe::newer_is_pending(self::CLASSNAME, $json, $first));

        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $first]);
        $second = $this->queue_identical_task(12);
        $this->assertTrue(task_dedupe::newer_is_pending(self::CLASSNAME, $json, $first));
        $this->assertFalse(task_dedupe::newer_is_pending(self::CLASSNAME, $json, $second));

        $other = json_encode(['cmid' => 8] + self::CUSTOMDATA);
        $this->assertFalse(task_dedupe::newer_is_pending(self::CLASSNAME, $other, $first));
        $this->assertFalse(task_dedupe::newer_is_pending('\\local_shula\\task\\bulk_sync', $json, $first));
    }

    /**
     * Queues one task identical to the one the tests ask about.
     *
     * @param int|null $attemptsavailable The remaining attempts to give it.
     * @return int The task's queue id.
     */
    private function queue_identical_task(?int $attemptsavailable): int {
        global $DB;

        $task = new \local_shula\task\send_webhook();
        $task->set_custom_data(self::CUSTOMDATA);
        $id = (int)\core\task\manager::queue_adhoc_task($task);
        $DB->set_field('task_adhoc', 'attemptsavailable', $attemptsavailable, ['id' => $id]);
        return (int)$id;
    }
}
