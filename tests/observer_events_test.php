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
 * Tests for what the event observers queue.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * The configuration gate, coalescing, the External tool removal check, and
 * the guard that keeps observer failures from the request.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\task\send_webhook::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class observer_events_test extends advanced_testcase {
    /** @var string The Shula tool host the tests configure. */
    private const HOST = 'shula-ai.com';

    /** @var string The module and course task class. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /** @var string The section task class. */
    private const SEND_SECTION_WEBHOOK = '\\local_shula\\task\\send_section_webhook';

    /**
     * Configures the plugin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Non-internal observers run only once the transaction commits.
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_lti_identifier', self::HOST, 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
    }

    /**
     * Nothing is queued until the institution id, the endpoint and the tool
     * host are all set.
     *
     * @param string $missing The setting left empty.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('setting_provider')]
    public function test_nothing_is_queued_until_the_plugin_is_configured(string $missing): void {
        $course = $this->shula_course();
        set_config($missing, '', 'local_shula');
        $this->clear_tasks();

        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        update_course((object)['id' => $course->id, 'fullname' => 'Renamed']);
        \core_courseformat\formatactions::cm($course->id)->delete((int)$page->cmid);

        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
        $this->assertSame([], $this->queued('\\local_shula\\task\\bulk_sync'));
    }

    /**
     * The settings the gate needs.
     *
     * @return array Setting name by case name.
     */
    public static function setting_provider(): array {
        return [
            'institution id' => ['shula_institution_id'],
            'endpoint'       => ['shula_webhook_endpoint'],
            'tool host'      => ['shula_lti_identifier'],
        ];
    }

    /**
     * Configured, the same changes are queued.
     *
     * @return void
     */
    public function test_a_configured_plugin_queues_module_events(): void {
        $course = $this->shula_course();
        $this->clear_tasks();

        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $this->assertSame(['file_created'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
        $this->assertSame((int)$page->cmid, $this->queued(self::SEND_WEBHOOK)[0]['cmid']);
    }

    /**
     * A module update is queued in a configured Shula course only.
     *
     * @return void
     */
    public function test_a_module_update_is_queued_only_in_a_configured_shula_course(): void {
        $course = $this->shula_course();
        $plain = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('page', ['course' => $plain->id]);
        $this->clear_tasks();

        $this->update_module($other->cmid);
        $this->assertSame([], $this->shula_tasks());

        set_config('shula_webhook_endpoint', '', 'local_shula');
        $this->update_module($page->cmid);
        $this->assertSame([], $this->shula_tasks());

        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
        $this->update_module($page->cmid);
        $this->assertSame(['file_updated'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
    }

    /**
     * Two edits of a course before cron runs queue one course sync.
     *
     * @return void
     */
    public function test_repeated_course_updates_queue_one_sync(): void {
        $course = $this->shula_course();
        $this->clear_tasks();

        update_course((object)['id' => $course->id, 'fullname' => 'First']);
        update_course((object)['id' => $course->id, 'fullname' => 'Second']);

        $this->assertSame(['course_sync'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
    }

    /**
     * A task already started does not cover a later change.
     *
     * @return void
     */
    public function test_a_started_task_does_not_absorb_a_later_change(): void {
        global $DB;
        $course = $this->shula_course();
        $this->clear_tasks();

        update_course((object)['id' => $course->id, 'fullname' => 'First']);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['classname' => self::SEND_WEBHOOK]);
        update_course((object)['id' => $course->id, 'fullname' => 'Second']);

        $this->assertCount(2, $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * A pending task that absorbed a later change reports a time no earlier
     * than that change, so Shula does not discard it as stale.
     *
     * @return void
     */
    public function test_a_pending_task_that_absorbed_a_change_reports_it_as_current(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen(1793664000);
        $course = $this->shula_course();
        $this->clear_tasks();

        // The first change queues the sync.
        update_course((object)['id' => $course->id, 'fullname' => 'First change']);
        $rows = $DB->get_records('task_adhoc', ['classname' => self::SEND_WEBHOOK]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $DB->set_field('task_adhoc', 'timecreated', $clock->time() - 600, ['id' => $row->id]);

        // A later change is absorbed by the pending task.
        $clock->bump(300);
        $changedat = $clock->time();
        update_course((object)['id' => $course->id, 'fullname' => 'Later change']);
        $this->assertCount(1, $this->queued(self::SEND_WEBHOOK));

        $task = new recording_send_webhook();
        $task->set_custom_data(json_decode($row->customdata));
        $task->set_id((int)$row->id);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }

        $this->assertCount(1, $task->sent);
        $this->assertSame('Later change', $task->sent[0]['course']['fullname']);
        $this->assertGreaterThanOrEqual($changedat, $task->sent[0]['occurred_at']);
    }

    /**
     * Section updates coalesce; section deletions never do.
     *
     * @return void
     */
    public function test_section_updates_coalesce_and_deletions_do_not(): void {
        global $DB;
        $course = $this->shula_course();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $this->clear_tasks();

        $context = \context_course::instance($course->id);
        $updated = \core\event\course_section_updated::create([
            'objectid' => $section->id, 'courseid' => $course->id, 'context' => $context,
            'other' => ['sectionnum' => 1],
        ]);
        observer::course_section_updated($updated);
        observer::course_section_updated($updated);

        $deleted = \core\event\course_section_deleted::create([
            'objectid' => $section->id, 'courseid' => $course->id, 'context' => $context,
            'other' => ['sectionnum' => 1, 'sectionname' => 'Topic 1'],
        ]);
        $deleted->add_record_snapshot('course_sections', $section);
        observer::course_section_deleted($deleted);
        observer::course_section_deleted($deleted);

        $actions = array_column($this->queued(self::SEND_SECTION_WEBHOOK), 'action');
        sort($actions);
        $this->assertSame(['section_deleted', 'section_deleted', 'section_updated'], $actions);
    }

    /**
     * Removing a Shula tool queues one check of the course, naming the
     * activity, for the task to judge when it runs.
     *
     * @return void
     */
    public function test_removing_a_shula_tool_queues_a_check(): void {
        $course = $this->shula_course();
        $second = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://' . self::HOST . '/lti/launch',
        ]);
        $this->clear_tasks();

        \core_courseformat\formatactions::cm($course->id)->delete((int)$second->cmid);

        $this->assertSame([[
            'event_type' => 'lti_tool_check',
            'courseid'   => (int)$course->id,
            'cmid'       => (int)$second->cmid,
            'modname'    => 'lti',
        ]], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * Removing a tool from a course that never used Shula, and that Shula
     * holds no data for, queues nothing.
     *
     * @return void
     */
    public function test_removing_a_tool_from_a_course_without_shula_queues_nothing(): void {
        $course = $this->getDataGenerator()->create_course();
        $tool = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://other.example.com/lti/launch',
        ]);
        $this->clear_tasks();

        \core_courseformat\formatactions::cm($course->id)->delete((int)$tool->cmid);

        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * Once Shula has gone from a course it holds data for, deleting an
     * activity is still reported, and removing a tool is still checked.
     *
     * @return void
     */
    public function test_a_known_course_without_shula_still_reports_deletions(): void {
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $tool = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://other.example.com/lti/launch',
        ]);
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        \core_courseformat\formatactions::cm($course->id)->delete((int)$page->cmid);
        \core_courseformat\formatactions::cm($course->id)->delete((int)$tool->cmid);

        $this->assertSame(
            ['file_deleted', 'lti_tool_check'],
            array_column($this->queued(self::SEND_WEBHOOK), 'event_type')
        );
    }

    /**
     * A failure inside an observer is reported to developers and never
     * reaches the request that fired the event.
     *
     * @return void
     */
    public function test_an_observer_failure_never_reaches_the_request(): void {
        global $DB;
        $course = $this->shula_course();
        // Warm the configuration cache, so only the course check reads the database.
        get_config('local_shula');
        $event = \core\event\course_updated::create([
            'objectid' => $course->id,
            'courseid' => $course->id,
            'context'  => \context_course::instance($course->id),
        ]);

        $realdb = $DB;
        $failing = $this->createMock(\moodle_database::class);
        $failing->method('get_records_sql')->willThrowException(new \dml_read_exception('simulated'));
        $DB = $failing;
        try {
            observer::course_updated($event);
        } finally {
            $DB = $realdb;
        }

        $this->assertDebuggingCalled(null, DEBUG_DEVELOPER);
    }

    /**
     * Every observer callback keeps a failure from the request: it reports
     * it for developers and queues nothing.
     *
     * @param string $callback The observer callback.
     * @param string $message  What the report starts with.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('callback_provider')]
    public function test_every_observer_failure_never_reaches_the_request(string $callback, string $message): void {
        global $DB;
        $course = $this->shula_course();
        $event = $this->event_for($callback, $course);
        $this->clear_tasks();

        $realdb = $DB;
        $DB = $this->failing_database();
        try {
            $result = observer::$callback($event);
        } finally {
            $DB = $realdb;
        }

        $this->assertNull($result);
        $this->assert_one_report($message);
        $this->assertSame([], $this->shula_tasks());
    }

    /**
     * The observer callbacks registered in db/events.php, and the report each
     * one makes of a failure.
     *
     * @return array Callback and report by case name.
     */
    public static function callback_provider(): array {
        $observer = 'local_shula: observer failed for ';
        $restore = 'local_shula: could not queue the sync of restored course ';
        return [
            'course deleted'        => ['course_deleted_cleanup', $observer . '\\core\\event\\course_deleted: '],
            'course updated'        => ['course_updated', $observer . '\\core\\event\\course_updated: '],
            'module created'        => ['course_module_created', $observer . '\\core\\event\\course_module_created: '],
            'module updated'        => ['course_module_updated', $observer . '\\core\\event\\course_module_updated: '],
            'module deleted'        => ['course_module_deleted', $observer . '\\core\\event\\course_module_deleted: '],
            'section created'       => ['course_section_created', $observer . '\\core\\event\\course_section_created: '],
            'section updated'       => ['course_section_updated', $observer . '\\core\\event\\course_section_updated: '],
            'section deleted'       => ['course_section_deleted', $observer . '\\core\\event\\course_section_deleted: '],
            'course restored'       => ['course_restored', $restore],
            'bin activity restored' => ['course_bin_item_restored', $restore],
        ];
    }

    /**
     * The restore helper reports a failure for developers and returns false,
     * for the restore hook, which calls it directly.
     *
     * @return void
     */
    public function test_a_restore_sync_that_fails_returns_false(): void {
        global $DB;
        $course = $this->shula_course();
        $this->clear_tasks();

        $realdb = $DB;
        $DB = $this->failing_database();
        try {
            $result = observer::sync_restored_course((int)$course->id);
        } finally {
            $DB = $realdb;
        }

        $this->assertFalse($result);
        $this->assert_one_report('local_shula: could not queue the sync of restored course ' . $course->id . ': ');
        $this->assertSame([], $this->shula_tasks());
    }

    /**
     * Nothing is queued inside a transaction until it commits, and nothing at
     * all when it rolls back.
     *
     * @return void
     */
    public function test_tasks_are_queued_only_when_the_transaction_commits(): void {
        global $DB;
        $course = $this->shula_course();
        $this->clear_tasks();

        $transaction = $DB->start_delegated_transaction();
        update_course((object)['id' => $course->id, 'fullname' => 'Committed']);
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
        $transaction->allow_commit();
        $this->assertCount(1, $this->queued(self::SEND_WEBHOOK));

        $this->clear_tasks();
        $transaction = $DB->start_delegated_transaction();
        update_course((object)['id' => $course->id, 'fullname' => 'Rolled back']);
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $e) {
            $this->assertSame('error', $e->errorcode);
        }
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * Unenrolling a student queues no Shula task.
     *
     * @return void
     */
    public function test_unenrolment_queues_nothing(): void {
        $course = $this->shula_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->clear_tasks();

        $instance = array_values(enrol_get_instances($course->id, true))[0];
        enrol_get_plugin($instance->enrol)->unenrol_user($instance, $student->id);

        $this->assertSame([], $this->shula_tasks());
    }

    /**
     * Creating a course queues nothing; adding the Shula tool to it queues one
     * full sync.
     *
     * @return void
     */
    public function test_a_new_course_is_synced_once_shula_is_added(): void {
        $this->clear_tasks();
        $course = $this->getDataGenerator()->create_course(['numsections' => 10]);
        $this->assertSame([], $this->shula_tasks());

        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://' . self::HOST . '/lti/launch',
        ]);

        $this->assertCount(1, $this->queued('\\local_shula\\task\\bulk_sync'));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * Creates a course with a Shula tool in it.
     *
     * @return \stdClass The course.
     */
    private function shula_course(): \stdClass {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://' . self::HOST . '/lti/launch',
        ]);
        return $course;
    }

    /**
     * Empties the adhoc task queue.
     *
     * @return void
     */
    private function clear_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }

    /**
     * Fires course_module_updated for a page, as editing its settings does.
     *
     * @param int $cmid The page's course module id.
     * @return void
     */
    private function update_module(int $cmid): void {
        \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('page', $cmid))->trigger();
    }

    /**
     * Asserts that exactly one developer report was made, and how it starts.
     *
     * @param string $start The start of the report.
     * @return void
     */
    private function assert_one_report(string $start): void {
        $messages = $this->getDebuggingMessages();
        $this->resetDebugging();
        $this->assertCount(1, $messages, implode(' | ', array_column($messages, 'message')));
        $this->assertStringStartsWith($start, $messages[0]->message);
        $this->assertSame(DEBUG_DEVELOPER, $messages[0]->level);
    }

    /**
     * Builds a database whose every query fails.
     *
     * @return \moodle_database The failing database.
     */
    private function failing_database(): \moodle_database {
        $failing = $this->createMock(\moodle_database::class);
        $methods = (new \ReflectionClass(\moodle_database::class))->getMethods(\ReflectionMethod::IS_PUBLIC);
        foreach ($methods as $method) {
            $name = $method->getName();
            if ($method->isStatic() || $method->isFinal() || str_starts_with($name, '__') || $name === 'dispose') {
                continue;
            }
            $failing->method($name)->willThrowException(new \dml_read_exception('simulated'));
        }
        return $failing;
    }

    /**
     * Fires the event a callback observes, with the observers held back, and
     * returns it.
     *
     * @param string    $callback The observer callback.
     * @param \stdClass $course   A Shula course.
     * @return \core\event\base The event.
     */
    private function event_for(string $callback, \stdClass $course): \core\event\base {
        $context = \context_course::instance($course->id);
        switch ($callback) {
            case 'course_restored':
                return \core\event\course_restored::create(['objectid' => $course->id, 'courseid' => $course->id,
                    'context' => $context, 'other' => ['type' => 'course', 'target' => 2, 'mode' => 10,
                    'operation' => 'restore', 'samesite' => true]]);
            case 'course_bin_item_restored':
                return \tool_recyclebin\event\course_bin_item_restored::create(['objectid' => 1,
                    'context' => $context, 'other' => ['name' => 'Page']]);
        }

        $sink = $this->redirectEvents();
        switch ($callback) {
            case 'course_deleted_cleanup':
                delete_course($this->getDataGenerator()->create_course(), false);
                break;
            case 'course_updated':
                update_course((object)['id' => $course->id, 'fullname' => 'Renamed']);
                break;
            case 'course_module_created':
                $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
                break;
            case 'course_module_updated':
                $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
                \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('page', $page->cmid))->trigger();
                break;
            case 'course_module_deleted':
                $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
                \core_courseformat\formatactions::cm($course->id)->delete((int)$page->cmid);
                break;
            case 'course_section_created':
                course_create_section($course);
                break;
            case 'course_section_updated':
                $section = get_fast_modinfo($course)->get_section_info(1);
                course_update_section($course, $section, ['name' => 'Renamed']);
                break;
            case 'course_section_deleted':
                course_delete_section($course, get_fast_modinfo($course)->get_section_info(1), true);
                break;
        }
        $events = array_filter($sink->get_events(), function (\core\event\base $event) use ($callback): bool {
            $name = $callback === 'course_deleted_cleanup' ? 'course_deleted' : $callback;
            return $event->eventname === '\\core\\event\\' . $name;
        });
        $sink->close();
        $this->assertNotEmpty($events, $callback);
        return end($events);
    }

    /**
     * Returns the class names of every queued Shula task.
     *
     * @return string[] The class names.
     */
    private function shula_tasks(): array {
        global $DB;
        return array_values($DB->get_fieldset_select('task_adhoc', 'classname', 'component = ?', ['local_shula']));
    }

    /**
     * Returns the custom data of every queued task of a class, in queue order.
     *
     * @param string $classname The task class.
     * @return array[] The custom data.
     */
    private function queued(string $classname): array {
        global $DB;
        $rows = $DB->get_records('task_adhoc', ['classname' => $classname], 'id');
        return array_values(array_map(fn($row) => json_decode($row->customdata, true), $rows));
    }
}
