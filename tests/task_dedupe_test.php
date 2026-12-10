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
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\task_dedupe::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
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
     * @param int|null $attemptsavailable The task's remaining attempts.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('live_attempts_provider')]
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
        $id = \core\task\manager::queue_adhoc_task($task);
        $DB->set_field('task_adhoc', 'attemptsavailable', $attemptsavailable, ['id' => $id]);
        return (int)$id;
    }
}
