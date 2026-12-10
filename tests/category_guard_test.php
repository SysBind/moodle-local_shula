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
 * Tests for what is sent, and not sent, for a course where Shula AI is off
 * and for an excluded activity.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\category_settings;
use local_shula\service\category_state;
use local_shula\service\course_registry;
use local_shula\service\payload_builder;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class category_guard_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(payload_builder::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\task\send_webhook::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\task\send_section_webhook::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\task\bulk_sync::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\hook\course_deletion::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class category_guard_test extends advanced_testcase {
    /** @var string The content task. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /** @var string The state message task. */
    private const STATE = '\\local_shula\\task\\send_course_state';

    /** @var string The full sync task. */
    private const BULK = '\\local_shula\\task\\bulk_sync';

    /** @var string The category resync task. */
    private const RESYNC = '\\local_shula\\task\\category_resync';

    /** @var string What a task prints when it drops itself for a course that is off. */
    private const DISABLED = '/Shula AI is disabled for course \\d+\\. Dropping the task\\./';

    /** @var \core_course_category A category where Shula AI is on. */
    private $on;

    /** @var \core_course_category A category where Shula AI is off. */
    private $off;

    /**
     * Configures the plugin and two categories.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Observers outside a transaction run at once.
        $this->preventResetByRollback();
        $this->setAdminUser();
        category_state::reset_caches();
        (new \ReflectionProperty(observer::class, 'activecoursecache'))->setValue(null, []);
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $this->on = $this->getDataGenerator()->create_category();
        $this->off = $this->getDataGenerator()->create_category();
        category_state::set_explicit($this->on->id, true);
        category_state::set_explicit($this->off->id, false);
    }

    /**
     * A course where Shula AI is off queues no content.
     *
     * @return void
     */
    public function test_a_course_that_is_off_queues_no_content(): void {
        $course = $this->shula_course($this->off);
        $this->clear_tasks();

        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        \core\event\course_module_updated::create_from_cm(get_fast_modinfo($course->id)->get_cm($page->cmid))->trigger();
        update_course((object)['id' => $course->id, 'fullname' => 'Renamed']);

        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
        $this->assertSame([], $this->queued(self::BULK));
    }

    /**
     * Adding the Shula tool tells Shula the course's state, on or off.
     *
     * @return void
     */
    public function test_adding_the_tool_queues_the_course_state(): void {
        $off = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $on = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        $this->clear_tasks();

        $this->add_tool($off);
        $this->add_tool($on);
        $this->getDataGenerator()->create_module('lti', ['course' => $on->id, 'toolurl' => 'https://other.example.com/']);

        $this->assertSame(
            [['courseid' => (int)$off->id], ['courseid' => (int)$on->id]],
            $this->queued(self::STATE)
        );
    }

    /**
     * A course Shula knows, moved into a category that is on, is synced in full.
     *
     * @return void
     */
    public function test_a_known_course_moved_into_a_category_that_is_on_is_synced(): void {
        $course = $this->shula_course($this->off);
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        update_course((object)['id' => $course->id, 'category' => $this->on->id]);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK), 'The full sync replaces the course sync.');
    }

    /**
     * A course moved into a category that is off hears its state, and nothing else.
     *
     * @return void
     */
    public function test_a_course_moved_into_a_category_that_is_off_queues_its_state_only(): void {
        $course = $this->shula_course($this->on);
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        update_course((object)['id' => $course->id, 'category' => $this->off->id]);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame([], $this->queued(self::BULK));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * Courses moved with move_courses(), as the course management page does:
     * into a category that is on, a known course hears its state and is synced
     * in full; back into one that is off, it hears its state only.
     *
     * @return void
     */
    public function test_courses_moved_with_move_courses(): void {
        $known = $this->shula_course($this->off);
        $unknown = $this->shula_course($this->off);
        course_registry::remember((int)$known->id);
        $this->clear_tasks();

        $this->assertTrue(move_courses([$known->id, $unknown->id], $this->on->id));

        $this->assertTrue(category_state::is_enabled_for_course((int)$known->id));
        $this->assertEqualsCanonicalizing(
            [['courseid' => (int)$known->id], ['courseid' => (int)$unknown->id]],
            $this->queued(self::STATE)
        );
        $this->assertSame([['courseid' => (int)$known->id]], $this->queued(self::BULK));

        $this->clear_tasks();
        $this->assertTrue(move_courses([$known->id], $this->off->id));
        $this->assertFalse(category_state::is_enabled_for_course((int)$known->id));
        $this->assertSame([['courseid' => (int)$known->id]], $this->queued(self::STATE));
        $this->assertSame([], $this->queued(self::BULK));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
    }

    /**
     * A category moved from a branch that is off into one that is on follows
     * its new parent at once. Its courses are brought up to date when its
     * setting is saved again, as the page says (the move itself runs no
     * plugin code): each Shula course hears its state, and a known one is
     * synced in full.
     *
     * @return void
     */
    public function test_a_moved_category_follows_its_new_parent_and_a_save_resyncs_it(): void {
        $moved = $this->getDataGenerator()->create_category(['parent' => $this->off->id]);
        $course = $this->shula_course($moved);
        course_registry::remember((int)$course->id);
        $this->assertFalse(category_state::is_enabled_for_course((int)$course->id));
        $this->clear_tasks();

        \core_course_category::get($moved->id)->change_parent($this->on->id);

        $this->assertTrue(category_state::is_enabled_for_course((int)$course->id));
        $this->assertSame((int)$this->on->id, category_state::get_course_source((int)$course->id));
        $this->assertSame([], $this->queued(self::STATE), 'The move itself queues nothing.');

        category_settings::save($moved->id, category_settings::STATE_INHERIT);
        $resync = new \local_shula\task\category_resync();
        $resync->set_custom_data($this->queued(self::RESYNC)[0]);
        ob_start();
        try {
            $resync->execute();
        } finally {
            ob_end_clean();
        }
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK));

        // Moved back, the category is off again.
        \core_course_category::get($moved->id)->change_parent($this->off->id);
        $this->assertFalse(category_state::is_enabled_for_course((int)$course->id));
        $this->assertSame((int)$this->off->id, category_state::get_course_source((int)$course->id));
    }

    /**
     * A course Shula does not know yet, moved between categories that are on,
     * keeps the course sync.
     *
     * @return void
     */
    public function test_an_unknown_course_moved_keeps_the_course_sync(): void {
        $course = $this->shula_course($this->on);
        $other = $this->getDataGenerator()->create_category(['parent' => $this->on->id]);
        $this->clear_tasks();

        update_course((object)['id' => $course->id, 'category' => $other->id]);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::STATE));
        $this->assertSame(['course_sync'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
    }

    /**
     * An excluded activity queues nothing, and its exclusion goes with it.
     *
     * @return void
     */
    public function test_an_excluded_activity_queues_nothing(): void {
        $course = $this->shula_course($this->on);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        category_state::set_cm_excluded($page->cmid, true);
        $this->clear_tasks();
        $cm = get_fast_modinfo($course->id)->get_cm($page->cmid);

        \core\event\course_module_created::create_from_cm($cm)->trigger();
        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));

        \core_courseformat\formatactions::cm($course->id)->delete($page->cmid);
        $this->assertFalse(category_state::is_cm_excluded($page->cmid));
    }

    /**
     * The content tasks drop themselves for a course turned off after they
     * were queued, and for an excluded activity.
     *
     * @return void
     */
    public function test_the_tasks_drop_themselves_for_a_course_that_is_off(): void {
        $course = $this->shula_course($this->off);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'file_created', 'courseid' => $course->id,
            'cmid' => $page->cmid, 'modname' => 'page']);
        $this->assertMatchesRegularExpression(self::DISABLED, $this->run_task($webhook));
        $this->assertSame([], $webhook->sent);

        $section = new recording_send_section_webhook();
        $section->set_custom_data(['courseid' => $course->id, 'sectionid' => 1, 'action' => 'section_updated']);
        $this->assertMatchesRegularExpression(self::DISABLED, $this->run_task($section));
        $this->assertSame([], $section->sent);

        $bulk = new recording_bulk_sync();
        $bulk->set_custom_data(['courseid' => $course->id]);
        $this->assertMatchesRegularExpression(self::DISABLED, $this->run_task($bulk));
        $this->assertSame([], $bulk->sent);

        // An excluded activity in a course that is on.
        update_course((object)['id' => $course->id, 'category' => $this->on->id]);
        category_state::set_cm_excluded($page->cmid, true);
        foreach (['file_created', 'file_updated'] as $type) {
            $webhook = new recording_send_webhook();
            $webhook->set_custom_data(['event_type' => $type, 'courseid' => $course->id,
                'cmid' => $page->cmid, 'modname' => 'page']);
            $this->assertMatchesRegularExpression('/is excluded from Shula AI/', $this->run_task($webhook));
            $this->assertSame([], $webhook->sent);
        }
    }

    /**
     * A deletion notice still goes for a course that is off.
     *
     * @return void
     */
    public function test_a_deletion_notice_goes_for_a_course_that_is_off(): void {
        $course = $this->shula_course($this->off);
        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'lti_tool_deleted', 'courseid' => $course->id, 'cmid' => null,
            'modname' => 'course', 'course_item' => ['moodle_course_id' => (int)$course->id, 'shula_enabled' => true]]);
        $this->run_task($webhook);
        $this->assertCount(1, $webhook->sent);
        $this->assertFalse($webhook->sent[0]['course']['shula_enabled']);
    }

    /**
     * Payloads say whether Shula AI is on, and carry a stub for an excluded activity.
     *
     * @return void
     */
    public function test_the_payloads(): void {
        $course = $this->shula_course($this->on);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        $label = $this->getDataGenerator()->create_module('label', ['course' => $course->id, 'section' => 1]);
        category_state::set_cm_excluded($page->cmid, true);

        $this->assertTrue(payload_builder::build_course_item(get_course($course->id))['shula_enabled']);
        $modinfo = get_fast_modinfo($course->id);
        $section = payload_builder::build_section_item($modinfo->get_section_info(1), $modinfo, true);
        $this->assertContains(['cmid' => (int)$page->cmid, 'modname' => 'page', 'shula_excluded' => true], $section['modules']);
        $this->assertContains((int)$label->cmid, array_column($section['modules'], 'course_module_id'));

        category_state::set_course_override($course->id, false);
        $this->assertFalse(payload_builder::build_course_item(get_course($course->id))['shula_enabled']);
    }

    /**
     * The supported activity types are one list, without the Shula tool.
     *
     * @return void
     */
    public function test_the_supported_types(): void {
        $this->assertTrue(payload_builder::is_supported_modname('page'));
        $this->assertFalse(payload_builder::is_supported_modname('lti'));
        $this->assertFalse(payload_builder::is_supported_modname('Page'));
        $this->assertSame(
            array_map(fn($m) => 'mod_' . $m, payload_builder::SUPPORTED_MODNAMES),
            array_keys(payload_builder::get_safe_teacher_fileareas())
        );
        $this->assertSame(['introattachment', 'intro'], payload_builder::get_safe_teacher_fileareas()['mod_assign']);
    }

    /**
     * A deleted course's own setting goes with it.
     *
     * @return void
     */
    public function test_a_deleted_course_loses_its_setting(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        $plain = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        category_state::set_course_override($course->id, false);

        ob_start();
        delete_course($course->id, false);
        delete_course($plain->id, false);
        ob_end_clean();

        $this->assertFalse(get_config('local_shula', 'course_state_' . $course->id));
    }

    /**
     * Creates a course with the Shula tool.
     *
     * @param \core_course_category $category The category.
     * @return \stdClass The course.
     */
    private function shula_course(\core_course_category $category): \stdClass {
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->add_tool($course);
        return $course;
    }

    /**
     * Adds the Shula tool to a course.
     *
     * @param \stdClass $course The course.
     * @return void
     */
    private function add_tool(\stdClass $course): void {
        $this->getDataGenerator()->create_module('lti', ['course' => $course->id, 'toolurl' => 'https://shula-ai.com/lti/launch']);
        (new \ReflectionProperty(observer::class, 'activecoursecache'))->setValue(null, []);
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
