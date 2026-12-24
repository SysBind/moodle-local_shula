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
 * Tests for the edges of the sync code Phase 5 changed: unconfigured sites,
 * missing records, retried failures and duplicate events.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\category_state;
use local_shula\service\payload_builder;
use local_shula\task\bulk_sync;
use local_shula\task\send_section_webhook;
use local_shula\task\send_webhook;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class sync_edges_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(payload_builder::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(send_webhook::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(send_section_webhook::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(bulk_sync::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class sync_edges_test extends advanced_testcase {
    /** @var string The content task. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /** @var string The section task. */
    private const SECTION = '\\local_shula\\task\\send_section_webhook';

    /** @var string The full sync task. */
    private const BULK = '\\local_shula\\task\\bulk_sync';

    /** @var \stdClass A course with the Shula tool, where Shula AI is on. */
    private $course;

    /**
     * Configures the plugin and a Shula course where Shula AI is on.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        category_state::reset_caches();
        (new \ReflectionProperty(observer::class, 'activecoursecache'))->setValue(null, []);
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $category = $this->getDataGenerator()->create_category();
        category_state::set_explicit($category->id, true);
        $this->course = $this->getDataGenerator()->create_course(['category' => $category->id, 'numsections' => 2]);
        $this->getDataGenerator()->create_module('lti', ['course' => $this->course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch']);
        (new \ReflectionProperty(observer::class, 'activecoursecache'))->setValue(null, []);
        $this->clear_tasks();
    }

    /**
     * An event raised twice queues one task.
     *
     * @return void
     */
    public function test_a_repeated_event_queues_one_task(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->clear_tasks();
        $cm = get_fast_modinfo($this->course->id)->get_cm($page->cmid);

        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        update_course((object)['id' => $this->course->id, 'fullname' => 'One']);
        update_course((object)['id' => $this->course->id, 'fullname' => 'Two']);

        $this->assertSame(
            ['file_updated', 'course_sync'],
            array_column($this->queued(self::SEND_WEBHOOK), 'event_type')
        );
    }

    /**
     * A module Shula published is never reported, and an id that cannot be a
     * module is not one.
     *
     * @return void
     */
    public function test_a_shula_module_is_not_reported(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'idnumber' => 'shula:1']);
        $this->clear_tasks();
        \core\event\course_module_updated::create_from_cm(get_fast_modinfo($this->course->id)->get_cm($page->cmid))->trigger();
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));

        $method = new \ReflectionMethod(observer::class, 'is_shula_managed_module');
        $this->assertFalse($method->invoke(null, 0));
    }

    /**
     * A deletion event without its snapshot falls back to the table.
     *
     * @return void
     */
    public function test_a_deletion_event_without_its_snapshot(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->clear_tasks();
        $event = \core\event\course_module_deleted::create([
            'courseid' => $this->course->id,
            'context'  => \context_module::instance($page->cmid),
            'objectid' => $page->cmid,
            'other'    => ['modulename' => 'page', 'instanceid' => $page->id],
        ]);
        $restored = \core\event\course_module_deleted::restore($event->get_data(), []);

        observer::course_module_deleted($restored);

        $this->assertSame(['file_deleted'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
    }

    /**
     * A restore into a course where Shula AI is off queues nothing; a section
     * deleted from a Shula course is reported.
     *
     * @return void
     */
    public function test_restores_and_section_deletions(): void {
        category_state::set_course_override($this->course->id, false);
        $event = \core\event\course_restored::create([
            'objectid' => $this->course->id,
            'userid'   => get_admin()->id,
            'context'  => \context_course::instance($this->course->id),
            'other'    => ['type' => \backup::TYPE_1COURSE, 'target' => \backup::TARGET_CURRENT_ADDING,
                'mode' => \backup::MODE_GENERAL, 'operation' => \backup::OPERATION_RESTORE, 'samesite' => true,
                'originalcourseid' => $this->course->id],
        ]);
        observer::course_restored($event);
        $this->assertSame([], $this->queued(self::BULK));

        category_state::set_course_override($this->course->id, null);
        $section = get_fast_modinfo($this->course->id)->get_section_info(2);
        \core_courseformat\formatactions::section($this->course->id)->delete($section);
        $this->assertSame(['section_deleted'], array_column($this->queued(self::SECTION), 'action'));
    }

    /**
     * Nothing is sent by an unconfigured site.
     *
     * @return void
     */
    public function test_an_unconfigured_site_sends_nothing(): void {
        set_config('shula_institution_id', '', 'local_shula');

        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'course_sync', 'courseid' => $this->course->id, 'cmid' => null]);
        $section = new recording_send_section_webhook();
        $section->set_custom_data(['courseid' => $this->course->id, 'sectionid' => 1, 'action' => 'section_updated']);
        $bulk = new recording_bulk_sync();
        $bulk->set_custom_data(['courseid' => $this->course->id]);

        foreach ([$webhook, $section, $bulk] as $task) {
            $this->run_task($task);
            $this->assertSame([], $task->sent);
        }
    }

    /**
     * A section or activity gone since its task was queued is skipped.
     *
     * @return void
     */
    public function test_a_missing_section_or_activity_is_skipped(): void {
        $section = new recording_send_section_webhook();
        $section->set_custom_data(['courseid' => $this->course->id, 'sectionid' => 999999, 'action' => 'section_updated']);
        $this->assertStringContainsString('Section not found in DB', $this->run_task($section));
        $this->assertSame([], $section->sent);

        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'file_updated', 'courseid' => $this->course->id, 'cmid' => 999999,
            'modname' => 'page']);
        $this->assertStringContainsString('not found in modinfo', $this->run_task($webhook));
        $this->assertSame([], $webhook->sent);
    }

    /**
     * A failure other than a 4xx is thrown, so Moodle retries.
     *
     * @return void
     */
    public function test_a_retryable_failure_is_thrown(): void {
        $failure = new \moodle_exception('webhook_failed', 'local_shula', '', 503);

        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'course_sync', 'courseid' => $this->course->id, 'cmid' => null]);
        $bulk = new recording_bulk_sync();
        $bulk->set_custom_data(['courseid' => $this->course->id]);

        foreach ([$webhook, $bulk] as $task) {
            $task->refusal = $failure;
            try {
                $this->run_task($task);
                $this->fail('The failure should have been thrown.');
            } catch (\moodle_exception $e) {
                $this->assertSame($failure, $e);
            }
        }
        // The course's Shula tool is not course material, as before.
        $this->assertDebuggingCalled("local_shula: skipping files for unsupported module type 'mod_lti'");
    }

    /**
     * Without an endpoint the real tasks send nothing and fail nothing.
     *
     * @return void
     */
    public function test_the_real_tasks_without_an_endpoint(): void {
        $webhook = new send_webhook();
        $webhook->set_custom_data(['event_type' => 'course_sync', 'courseid' => $this->course->id, 'cmid' => null]);
        $section = new send_section_webhook();
        $section->set_custom_data(['courseid' => $this->course->id, 'sectionid' =>
            get_fast_modinfo($this->course->id)->get_section_info(1)->id, 'action' => 'section_updated']);
        $bulk = new bulk_sync();
        $bulk->set_custom_data(['courseid' => $this->course->id]);

        foreach ([$webhook, $section, $bulk] as $task) {
            $this->run_task($task);
        }
        $this->assertFalse(service\course_registry::is_known((int)$this->course->id));
        $this->resetDebugging();
    }

    /**
     * The course item carries the course's own language, and the opt-out tag
     * falls back to no-shula.
     *
     * @return void
     */
    public function test_the_course_language_and_the_default_tag(): void {
        $course = get_course($this->course->id);
        $course->lang = 'he';
        $this->assertSame('he', payload_builder::build_course_item($course)['lang']);

        set_config('shula_opt_out_tag', '', 'local_shula');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        \core_tag_tag::set_item_tags(
            'core',
            'course_modules',
            $page->cmid,
            \context_module::instance($page->cmid),
            ['no-shula']
        );
        $module = payload_builder::build_module_item(get_fast_modinfo($this->course->id)->get_cm($page->cmid));
        $this->assertTrue($module['ai_restricted']);
    }

    /**
     * Runs a task, returning what it printed.
     *
     * @param \core\task\adhoc_task $task The task.
     * @return string Its output.
     */
    private function run_task(\core\task\adhoc_task $task): string {
        ob_start();
        try {
            $task->execute();
        } finally {
            $trace = ob_get_clean();
        }
        return $trace;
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
