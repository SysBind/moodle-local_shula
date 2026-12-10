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
 * Tests for the course state messages and the resync after a change.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\category_state;
use local_shula\service\category_sync;
use local_shula\service\course_registry;
use local_shula\task\category_resync;
use local_shula\task\send_course_state;
use local_shula\tests\fixtures\recording_send_course_state;
use local_shula\tests\fixtures\small_batch_category_resync;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/recording_tasks.php');
require_once(__DIR__ . '/fixtures/small_batch_category_resync.php');

/**
 * Class course_state_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(category_sync::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_resync::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(send_course_state::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class course_state_test extends advanced_testcase {
    /** @var string The resync task. */
    private const RESYNC = '\\local_shula\\task\\category_resync';

    /** @var string The state message task. */
    private const STATE = '\\local_shula\\task\\send_course_state';

    /** @var string The full sync task. */
    private const BULK = '\\local_shula\\task\\bulk_sync';

    /** @var string The institution id. */
    private const INSTITUTION = 'inst-test';

    /**
     * Configures the plugin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        category_state::reset_caches();
        set_config('shula_institution_id', self::INSTITUTION, 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
    }

    /**
     * A category change queues one resync, once.
     *
     * @return void
     */
    public function test_a_category_change_queues_one_resync(): void {
        $category = $this->getDataGenerator()->create_category();
        category_sync::after_state_change($category->id, null, true, category_sync::SCOPE_THIS_ONLY);
        category_sync::after_state_change($category->id, null, true, category_sync::SCOPE_THIS_ONLY);
        category_sync::after_state_change($category->id, true, false);

        $this->assertSame([
            ['categoryid' => (int)$category->id, 'offset' => 0, 'scope' => 'this_only'],
            ['categoryid' => (int)$category->id, 'offset' => 0, 'scope' => 'subtree'],
        ], $this->queued(self::RESYNC));
    }

    /**
     * An unknown resync scope is a coding error.
     *
     * @return void
     */
    public function test_an_unknown_scope_is_refused(): void {
        $this->expectException(\coding_exception::class);
        category_sync::after_state_change(1, null, true, 'everything');
    }

    /**
     * A course-level change tells Shula, and a course back on is synced in full.
     *
     * @return void
     */
    public function test_a_course_change_queues_its_state_and_a_sync_when_on(): void {
        [$category, $course] = $this->shula_course();
        $plain = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->clear_tasks();

        category_sync::after_course_change($plain->id);
        $this->assertSame([], $this->queued(self::STATE));

        category_sync::after_course_change($course->id);
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame([], $this->queued(self::BULK), 'Shula AI is off: no sync.');

        $this->clear_tasks();
        category_state::set_explicit($category->id, true);
        course_registry::remember((int)$course->id);
        category_sync::after_course_change($course->id);
        category_sync::after_course_change($course->id);
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK));
    }

    /**
     * Without a tool host no course uses Shula.
     *
     * @return void
     */
    public function test_no_course_uses_shula_without_a_tool_host(): void {
        [, $course] = $this->shula_course();
        $this->assertTrue(category_sync::course_uses_shula($course->id));
        set_config('shula_lti_identifier', '', 'local_shula');
        $this->assertFalse(category_sync::course_uses_shula($course->id));
    }

    /**
     * The resync reaches every Shula course of the subtree, and syncs those
     * that are on and known.
     *
     * @return void
     */
    public function test_the_resync_reaches_the_subtree(): void {
        [$category, $known] = $this->shula_course();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        [, $unknown] = $this->shula_course($child);
        $this->getDataGenerator()->create_course(['category' => $child->id]);
        course_registry::remember((int)$known->id);
        category_state::set_explicit($category->id, true);
        $this->clear_tasks();

        $this->run_resync(new category_resync(), $category->id, 'subtree');

        $this->assertSame(
            [['courseid' => (int)$known->id], ['courseid' => (int)$unknown->id]],
            $this->queued(self::STATE)
        );
        $this->assertSame([['courseid' => (int)$known->id]], $this->queued(self::BULK));
        $this->assertSame([], $this->queued(self::RESYNC), 'One batch was enough.');
    }

    /**
     * "This category only" skips the branches with their own setting.
     *
     * @return void
     */
    public function test_this_category_only_skips_the_branches_with_their_own_setting(): void {
        [$category, $course] = $this->shula_course();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        $grandchild = $this->getDataGenerator()->create_category(['parent' => $child->id]);
        $this->shula_course($grandchild);
        category_state::set_explicit($child->id, true);

        $this->assertSame([(int)$course->id], category_resync::affected_course_ids($category->id, 'this_only'));
        $this->assertCount(1, category_resync::affected_course_ids($child->id, 'this_only'));
        $this->assertCount(2, category_resync::affected_course_ids($category->id, 'subtree'));
        $this->assertSame([], category_resync::affected_course_ids(999999, 'subtree'));
    }

    /**
     * When every branch below has its own setting, nothing is affected.
     *
     * @return void
     */
    public function test_this_category_only_with_every_branch_set(): void {
        $category = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $category->id]);
        $this->shula_course($child);
        category_state::set_explicit($child->id, true);
        $this->assertSame([], category_resync::affected_course_ids($category->id, 'this_only'));
    }

    /**
     * A long resync runs in batches, each queuing the next.
     *
     * @return void
     */
    public function test_a_long_resync_runs_in_batches(): void {
        $category = $this->getDataGenerator()->create_category();
        for ($i = 0; $i < 3; $i++) {
            $this->shula_course($category);
        }
        $this->clear_tasks();

        $this->run_resync(new small_batch_category_resync(), $category->id, 'subtree');
        $this->assertCount(2, $this->queued(self::STATE));
        $this->assertSame(
            [['categoryid' => (int)$category->id, 'offset' => 2, 'scope' => 'subtree']],
            $this->queued(self::RESYNC)
        );

        $this->clear_tasks();
        $this->run_resync(new small_batch_category_resync(), $category->id, 'subtree', 2);
        $this->assertCount(1, $this->queued(self::STATE));
        $this->assertSame([], $this->queued(self::RESYNC));
    }

    /**
     * The task names are translated.
     *
     * @return void
     */
    public function test_the_task_names(): void {
        $this->assertSame(get_string('task_category_resync', 'local_shula'), (new category_resync())->get_name());
        $this->assertSame(get_string('task_send_course_state', 'local_shula'), (new send_course_state())->get_name());
    }

    /**
     * A course where Shula AI is on is reported enabled, with the category
     * that decides it, and the delivery is logged.
     *
     * @return void
     */
    public function test_an_enabled_course_is_reported_enabled(): void {
        [$category, $course] = $this->shula_course();
        category_state::set_explicit($category->id, true);
        $sink = $this->redirectEvents();

        $task = $this->run_state($course->id);

        $this->assertCount(1, $task->sent);
        $payload = $task->sent[0];
        $this->assertSame('course_enabled', $payload['event_type']);
        $this->assertSame(self::INSTITUTION, $payload['institution_id']);
        $this->assertSame((int)$course->id, $payload['course']['moodle_course_id']);
        $this->assertTrue($payload['course']['shula_enabled']);
        $this->assertSame((int)$category->id, $payload['state_source_categoryid']);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\course_state_sent));
        $this->assertCount(1, $events);
        $this->assertSame('enabled', $events[0]->other['state']);
        $this->assertSame(0, (int)$events[0]->userid);
        // A state message is not a sync: Shula does not learn the course from it.
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * A course where Shula AI is off is reported disabled.
     *
     * @return void
     */
    public function test_a_disabled_course_is_reported_disabled(): void {
        [$category, $course] = $this->shula_course();
        category_state::set_explicit($category->id, false);

        $task = $this->run_state($course->id);

        $this->assertSame('course_disabled', $task->sent[0]['event_type']);
        $this->assertFalse($task->sent[0]['course']['shula_enabled']);
        $this->assertSame((int)$category->id, $task->sent[0]['state_source_categoryid']);
    }

    /**
     * Nothing is sent without an institution, for a course that is gone, or
     * for a course without the Shula tool.
     *
     * @return void
     */
    public function test_nothing_is_sent_when_there_is_nothing_to_report(): void {
        [, $course] = $this->shula_course();
        $plain = $this->getDataGenerator()->create_course();

        $this->assertSame([], $this->run_state(999999)->sent);
        $this->assertSame([], $this->run_state($plain->id)->sent);
        set_config('shula_institution_id', '', 'local_shula');
        $this->assertSame([], $this->run_state($course->id)->sent);
    }

    /**
     * A refused message is logged; a 4xx is dropped and anything else retried.
     *
     * @return void
     */
    public function test_a_refused_message_is_logged_and_retried_unless_4xx(): void {
        [, $course] = $this->shula_course();
        $sink = $this->redirectEvents();

        $task = $this->run_state($course->id, new \moodle_exception('webhook_failed', 'local_shula', '', 404));
        $this->assertCount(1, $task->sent);

        foreach ([[503, 'webhook_failed', 503], ['timeout', 'webhook_transport_failed', 0]] as [$a, $code, $status]) {
            try {
                $this->run_state($course->id, new \moodle_exception($code, 'local_shula', '', $a));
                $this->fail('The task should have re-thrown.');
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
        }

        $failed = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\course_state_send_failed));
        $this->assertSame([404, 503, 0], array_map(fn($e) => $e->other['httpstatus'], $failed));
        $this->assertSame('disabled', $failed[0]->other['state']);
    }

    /**
     * An undelivered message (no endpoint) logs nothing.
     *
     * @return void
     */
    public function test_an_undelivered_message_logs_nothing(): void {
        [, $course] = $this->shula_course();
        $sink = $this->redirectEvents();

        $task = new send_course_state();
        $task->set_custom_data(['courseid' => (int)$course->id]);
        ob_start();
        $task->execute();
        ob_end_clean();

        $this->assertSame([], array_filter($sink->get_events(), fn($e) => $e instanceof event\course_state_sent));
    }

    /**
     * Creates a course with the Shula tool.
     *
     * @param \core_course_category|null $category The category, or a new one.
     * @return array The category and the course.
     */
    private function shula_course(?\core_course_category $category = null): array {
        $generator = $this->getDataGenerator();
        $category = $category ?? $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $generator->create_module('lti', ['course' => $course->id, 'toolurl' => 'https://shula-ai.com/lti/launch']);
        return [$category, $course];
    }

    /**
     * Runs a resync task.
     *
     * @param category_resync $task       The task.
     * @param int             $categoryid The category.
     * @param string          $scope      The scope.
     * @param int             $offset     The offset.
     * @return void
     */
    private function run_resync(category_resync $task, int $categoryid, string $scope, int $offset = 0): void {
        $task->set_custom_data(['categoryid' => $categoryid, 'offset' => $offset, 'scope' => $scope]);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Runs a recording state task.
     *
     * @param int                    $courseid The course.
     * @param \moodle_exception|null $refusal  What the send throws.
     * @return recording_send_course_state The task.
     */
    private function run_state(int $courseid, ?\moodle_exception $refusal = null): recording_send_course_state {
        $task = new recording_send_course_state();
        $task->set_custom_data(['courseid' => $courseid]);
        $task->refusal = $refusal;
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
        return $task;
    }

    /**
     * Removes every queued task.
     *
     * @return void
     */
    private function clear_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }

    /**
     * Returns the custom data of the queued tasks of one class, oldest first.
     *
     * @param string $classname The task class.
     * @return array[] Their custom data.
     */
    private function queued(string $classname): array {
        global $DB;
        $records = $DB->get_records('task_adhoc', ['classname' => $classname], 'id ASC');
        return array_values(array_map(fn($r) => json_decode($r->customdata, true), $records));
    }
}
