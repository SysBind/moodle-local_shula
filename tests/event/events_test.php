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
 * Tests for the Shula AI events.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

use advanced_testcase;

/**
 * Class events_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(shula_event::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_settings_viewed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_enabled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_disabled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_inherit_set::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_subtree_reset::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_reset_confirmation_viewed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_setting_viewed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_setting_updated::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_shula_disabled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_shula_enabled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(activity_exclusion_added::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(activity_exclusion_removed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_state_sent::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(course_state_send_failed::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class events_test extends advanced_testcase {
    /** @var array The objects the events are about. */
    private $objects = [];

    /**
     * Creates a category, a course and an activity.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $this->objects = [
            'cat'    => [\context_coursecat::instance($category->id), (int)$category->id],
            'course' => [\context_course::instance($course->id), (int)$course->id],
            'cm'     => [\context_module::instance($page->cmid), (int)$page->cmid],
        ];
    }

    /**
     * Every event, with valid other data.
     *
     * @return array[] The event name, its object kind, its other data and its CRUD letter.
     */
    public static function event_provider(): array {
        return [
            'category_settings_viewed' => ['category_settings_viewed', 'cat', [], 'r'],
            'category_enabled' => ['category_enabled', 'cat', ['previous' => 'inherit'], 'u'],
            'category_disabled' => ['category_disabled', 'cat', ['previous' => '1', 'scope' => 'reset'], 'u'],
            'category_inherit_set' => ['category_inherit_set', 'cat', ['previous' => '0'], 'u'],
            'category_subtree_reset' => [
                'category_subtree_reset', 'cat', ['categoriescleared' => 2, 'coursescleared' => 1, 'cmscleared' => 3], 'd',
            ],
            'category_reset_confirmation_viewed' => [
                'category_reset_confirmation_viewed', 'cat', ['categories' => 2, 'courses' => 5], 'r',
            ],
            'course_setting_viewed' => ['course_setting_viewed', 'course', ['editable' => true], 'r'],
            'course_setting_updated' => ['course_setting_updated', 'course', ['previous' => 'follow', 'new' => 'disabled'], 'u'],
            'course_shula_disabled' => ['course_shula_disabled', 'course', [], 'u'],
            'course_shula_enabled' => ['course_shula_enabled', 'course', [], 'u'],
            'activity_exclusion_added' => ['activity_exclusion_added', 'cm', ['modname' => 'page'], 'c'],
            'activity_exclusion_removed' => ['activity_exclusion_removed', 'cm', ['modname' => 'page'], 'd'],
            'course_state_sent' => ['course_state_sent', 'course', ['state' => 'enabled'], 'r'],
            'course_state_send_failed' => ['course_state_send_failed', 'course', ['state' => 'disabled', 'httpstatus' => 503], 'r'],
        ];
    }

    /**
     * Each event is logged with its name, description, URL and mappings.
     *
     * @param string $name  The event class name.
     * @param string $kind  The kind of object it is about.
     * @param array  $other Its other data.
     * @param string $crud  Its CRUD letter.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('event_provider')]
    public function test_each_event_is_logged_completely(string $name, string $kind, array $other, string $crud): void {
        [$context, $objectid] = $this->objects[$kind];
        $class = '\\local_shula\\event\\' . $name;
        $this->setAdminUser();
        $sink = $this->redirectEvents();

        $params = ['context' => $context, 'objectid' => $objectid];
        if ($other) {
            $params['other'] = $other;
        }
        $class::create($params)->trigger();

        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf($class, $event);
        $this->assertSame($crud, $event->crud);
        $this->assertSame(\core\event\base::LEVEL_OTHER, $event->edulevel);
        $this->assertSame(get_string('event_' . $name, 'local_shula'), $class::get_name());
        $this->assertStringContainsString((string)$objectid, $event->get_description());
        $this->assertStringNotContainsString('{', $event->get_description());
        $this->assertInstanceOf(\moodle_url::class, $event->get_url());
        $this->assertFalse($class::get_other_mapping());
        $this->assertSame(array_keys($other), $class::allowed_other_keys());
        $mapping = $class::get_objectid_mapping();
        if ($kind === 'cat') {
            $this->assertSame(\core\event\base::NOT_MAPPED, $mapping);
        } else {
            $this->assertIsArray($mapping);
        }
        $this->assertEventContextNotUsed($event);
    }

    /**
     * The descriptions name the choice that was made.
     *
     * @return void
     */
    public function test_the_descriptions_name_the_choice(): void {
        [$catcontext, $categoryid] = $this->objects['cat'];
        [$coursecontext, $courseid] = $this->objects['course'];

        $only = category_disabled::create(['context' => $catcontext, 'objectid' => $categoryid,
            'other' => ['previous' => 'inherit', 'scope' => 'only']]);
        $this->assertStringContainsString('disable this category only', $only->get_description());
        $reset = category_disabled::create(['context' => $catcontext, 'objectid' => $categoryid,
            'other' => ['previous' => 'inherit', 'scope' => 'reset']]);
        $this->assertStringContainsString('reset all subcategories', $reset->get_description());

        $readonly = course_setting_viewed::create(['context' => $coursecontext, 'objectid' => $courseid,
            'other' => ['editable' => false]]);
        $this->assertStringContainsString('read-only', $readonly->get_description());
    }

    /**
     * Other data outside the allowlist is refused.
     *
     * @param string $name  The event class name.
     * @param string $kind  The kind of object it is about.
     * @param mixed  $other The other data.
     * @param string $error The expected message.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_provider')]
    public function test_invalid_other_data_is_refused(string $name, string $kind, $other, string $error): void {
        [$context, $objectid] = $this->objects[$kind];
        $class = '\\local_shula\\event\\' . $name;
        $this->expectException(\coding_exception::class);
        $this->expectExceptionMessage($error);
        $class::create(['context' => $context, 'objectid' => $objectid, 'other' => $other]);
    }

    /**
     * Invalid other data.
     *
     * @return array[] The event, its object kind, the other data and the error.
     */
    public static function invalid_provider(): array {
        return [
            'none expected' => ['course_shula_disabled', 'course', ['x' => 1], 'This event carries no other data.'],
            'not an array' => ['course_state_sent', 'course', 'enabled', 'The other data must be an array.'],
            'unexpected key' => ['course_state_sent', 'course', ['state' => 'enabled', 'token' => 'x'],
                "Unexpected key 'token' in the other data."],
            'missing key' => ['course_state_send_failed', 'course', ['state' => 'enabled'],
                "The 'httpstatus' value must be set in other."],
            'not an int' => ['course_state_send_failed', 'course', ['state' => 'enabled', 'httpstatus' => '503'],
                "The 'httpstatus' value in other is not valid."],
            'not a bool' => ['course_setting_viewed', 'course', ['editable' => 1],
                "The 'editable' value in other is not valid."],
            'not a module name' => ['activity_exclusion_added', 'cm', ['modname' => '../page'],
                "The 'modname' value in other is not valid."],
            'empty module name' => ['activity_exclusion_added', 'cm', ['modname' => ''],
                "The 'modname' value in other is not valid."],
            'not in the list' => ['category_disabled', 'cat', ['previous' => 'inherit', 'scope' => 'all'],
                "The 'scope' value in other is not valid."],
        ];
    }
}
