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
 * Tests for the text of hidden activities.
 *
 * Shula never ingests what students cannot see, so a hidden page's text has
 * no reader there. The plugin keeps sending hidden activities, and the
 * activities of hidden sections, with their names and file details, so Shula
 * keeps their items and atoms, but without the text of pages, labels and
 * descriptions; the event that shows them again sends it back. The course's
 * own visibility is never read: showing a course sends a course_sync with no
 * modules, so text withheld for a hidden course would never come back.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\payload_builder;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class hidden_text_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\payload_builder::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class hidden_text_test extends advanced_testcase {
    /** @var string A page's body. */
    private const PAGE_TEXT = '<p>Every Cauchy sequence of real numbers converges.</p>';

    /** @var string An activity's description. */
    private const INTRO_TEXT = '<p>Read this before the lecture on completeness.</p>';

    /** @var string A label's text, which Moodle stores as its description. */
    private const LABEL_TEXT = '<p>Bring the problem sheet to the tutorial.</p>';

    /** @var string[] The item types that carry text. */
    private const TEXT_TYPES = ['description', 'page', 'label'];

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass A page with a description, in section 1. */
    private $page;

    /** @var \stdClass A label, in section 1. */
    private $label;

    /** @var \stdClass A URL with a description, in section 1. */
    private $url;

    /** @var \stdClass A file resource with a description, in section 1. */
    private $resource;

    /**
     * Builds a course whose section 1 holds a page, a label, a URL and a file.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Shula AI is off by default: these tests run in a category where it is on.
        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');
        \local_shula\service\category_state::reset_caches();
        // The resource generator stores its file as the current user.
        $this->setAdminUser();
        set_config('shula_institution_id', 'inst-test', 'local_shula');

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['numsections' => 1]);
        $insection = ['course' => $this->course->id, 'section' => 1];
        $this->page = $generator->create_module(
            'page',
            $insection + ['intro' => self::INTRO_TEXT, 'content' => self::PAGE_TEXT]
        );
        $this->label = $generator->create_module('label', $insection + ['intro' => self::LABEL_TEXT]);
        $this->url = $generator->create_module(
            'url',
            $insection + ['intro' => self::INTRO_TEXT, 'externalurl' => 'https://example.com/reading']
        );
        $this->resource = $generator->create_module('resource', $insection + ['intro' => self::INTRO_TEXT]);
    }

    /**
     * A hidden activity goes without its text, and with everything else.
     *
     * @return void
     */
    public function test_a_hidden_activity_is_sent_without_its_text(): void {
        foreach (['page' => $this->page, 'label' => $this->label, 'url' => $this->url] as $name => $activity) {
            $visible = $this->module_node($activity->cmid);
            set_coursemodule_visible($activity->cmid, 0);

            $hidden = $this->module_node($activity->cmid);

            $this->assertSame(0, $hidden['is_visible']);
            $this->assertNotEmpty(self::text_items($hidden), "The hidden {$name} lost its text items.");
            foreach (self::text_items($hidden) as $item) {
                $this->assertNull($item['content'], "The hidden {$name} sent the text of its {$item['type']} item.");
            }
            $this->assertSame(
                self::shape($visible),
                self::shape($hidden),
                "Hiding the {$name} changed more than its text."
            );
        }
    }

    /**
     * The activities of a hidden section go without their text.
     *
     * Core hides each of them with the section
     * (core_courseformat\local\sectionactions::transfer_visibility_to_cms).
     *
     * @return void
     */
    public function test_the_activities_of_a_hidden_section_are_sent_without_their_text(): void {
        $visible = $this->section_node();
        $this->hide_section_1();

        $hidden = $this->section_node();

        $this->assertSame(0, $hidden['is_visible']);
        $this->assertCount(4, $hidden['modules']);
        foreach ($hidden['modules'] as $module) {
            foreach (self::text_items($module) as $item) {
                $this->assertNull(
                    $item['content'],
                    "{$module['modname']} in the hidden section sent the text of its {$item['type']} item."
                );
            }
        }
        $this->assertSame(
            array_map([self::class, 'shape'], $visible['modules']),
            array_map([self::class, 'shape'], $hidden['modules']),
            'Hiding the section changed more than the text.'
        );
    }

    /**
     * An activity left available in a hidden section goes without its text too.
     *
     * Its own flag says visible, so the section's flag has to be read. Shula
     * treats it as hidden, since its effective visibility includes the section.
     *
     * @return void
     */
    public function test_an_activity_left_available_in_a_hidden_section_is_sent_without_its_text(): void {
        set_config('allowstealth', 1);
        $this->hide_section_1();
        set_coursemodule_visible($this->page->cmid, 1, 0);

        $module = $this->module_node($this->page->cmid);

        $this->assertSame(1, $module['is_visible'], 'The page should be available in its hidden section.');
        $this->assertCount(2, self::text_items($module));
        foreach (self::text_items($module) as $item) {
            $this->assertNull($item['content'], "The available page in a hidden section sent its {$item['type']} text.");
        }
    }

    /**
     * A visible activity in a hidden course keeps its text.
     *
     * Showing the course again sends a course_sync with no modules, so text
     * withheld here would never come back.
     *
     * @return void
     */
    public function test_a_visible_activity_in_a_hidden_course_keeps_its_text(): void {
        global $DB;
        $DB->set_field('course', 'visible', 0, ['id' => $this->course->id]);

        $module = $this->module_node($this->page->cmid);

        $this->assertSame([self::INTRO_TEXT, self::PAGE_TEXT], array_column(self::text_items($module), 'content'));
    }

    /**
     * A hidden activity's files and addresses go exactly as before.
     *
     * @return void
     */
    public function test_files_and_addresses_are_sent_unchanged_when_hidden(): void {
        foreach (['resource' => $this->resource, 'url' => $this->url] as $name => $activity) {
            $visible = self::other_items($this->module_node($activity->cmid));
            set_coursemodule_visible($activity->cmid, 0);

            $hidden = self::other_items($this->module_node($activity->cmid));

            $this->assertNotEmpty($visible, "The {$name} sent no file or address to compare.");
            $this->assertSame(
                self::without_timestamps($visible),
                self::without_timestamps($hidden),
                "Hiding the {$name} changed its files or address."
            );
        }
    }

    /**
     * All three tasks that send a module withhold a hidden page's text.
     *
     * The page is sent with its text while visible, through the same path, so
     * the absence below cannot come from the page not being found.
     *
     * @return void
     */
    public function test_every_task_sends_a_hidden_page_without_its_text(): void {
        global $DB;

        $visible = $this->run_and_find_page(new recording_send_webhook(), [
            'event_type' => 'file_updated', 'courseid' => $this->course->id,
            'cmid' => $this->page->cmid, 'modname' => 'page',
        ]);
        $this->assertSame([self::INTRO_TEXT, self::PAGE_TEXT], array_column(self::text_items($visible), 'content'));

        set_coursemodule_visible($this->page->cmid, 0);
        $sectionid = $DB->get_field('course_sections', 'id', ['course' => $this->course->id, 'section' => 1]);
        $tasks = [
            'file_updated' => [new recording_send_webhook(), [
                'event_type' => 'file_updated', 'courseid' => $this->course->id,
                'cmid' => $this->page->cmid, 'modname' => 'page',
            ]],
            'section_updated' => [new recording_send_section_webhook(), [
                'courseid' => $this->course->id, 'sectionid' => $sectionid, 'action' => 'section_updated',
            ]],
            'bulk_sync' => [new recording_bulk_sync(), ['courseid' => $this->course->id]],
        ];

        foreach ($tasks as $event => [$task, $data]) {
            $page = $this->run_and_find_page($task, $data);

            $this->assertSame(0, $page['is_visible'], "{$event} sent the page as visible.");
            $this->assertCount(2, self::text_items($page), "{$event} lost the page's text items.");
            foreach (self::text_items($page) as $item) {
                $this->assertNull($item['content'], "{$event} sent the hidden page's {$item['type']} text.");
            }
        }
    }

    /**
     * Builds one activity's module node from freshly rebuilt course data.
     *
     * @param int $cmid The course module id.
     * @return array The node.
     */
    private function module_node(int $cmid): array {
        rebuild_course_cache($this->course->id, true);
        return payload_builder::build_module_item(get_fast_modinfo($this->course->id)->get_cm($cmid));
    }

    /**
     * Builds section 1's node, with its modules, from freshly rebuilt course data.
     *
     * @return array The node.
     */
    private function section_node(): array {
        rebuild_course_cache($this->course->id, true);
        $modinfo = get_fast_modinfo($this->course->id);
        return payload_builder::build_section_item($modinfo->get_section_info(1), $modinfo, true);
    }

    /**
     * Runs a recording task and returns the page's module node from what it sent.
     *
     * @param \core\task\adhoc_task $task A recording task.
     * @param array $data Its custom data.
     * @return array The page's node.
     */
    private function run_and_find_page(\core\task\adhoc_task $task, array $data): array {
        $task->set_custom_data($data);
        rebuild_course_cache($this->course->id, true);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
        $this->assertNotEmpty($task->sent, get_class($task) . ' sent nothing.');
        $page = self::find_module($task->sent, (int)$this->page->cmid);
        $this->assertNotNull($page, get_class($task) . ' did not send the page.');
        return $page;
    }

    /**
     * Finds a module node by course module id, at any depth.
     *
     * @param array $data Payloads, or a part of one.
     * @param int $cmid The course module id.
     * @return array|null The node, or null when absent.
     */
    private static function find_module(array $data, int $cmid): ?array {
        if (($data['course_module_id'] ?? null) === $cmid && isset($data['files'])) {
            return $data;
        }
        foreach ($data as $value) {
            if (is_array($value) && ($found = self::find_module($value, $cmid)) !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * Returns a module node's text items: descriptions, page bodies, labels.
     *
     * @param array $module The node.
     * @return array[] The items, in sent order.
     */
    private static function text_items(array $module): array {
        return array_values(array_filter(
            $module['files'],
            fn(array $item): bool => in_array($item['type'], self::TEXT_TYPES, true)
        ));
    }

    /**
     * Returns a module node's other items: files and addresses.
     *
     * @param array $module The node.
     * @return array[] The items, in sent order.
     */
    private static function other_items(array $module): array {
        return array_values(array_filter(
            $module['files'],
            fn(array $item): bool => !in_array($item['type'], self::TEXT_TYPES, true)
        ));
    }

    /**
     * Returns a module node without its visibility, its items' text and Moodle's timestamps.
     *
     * @param array $module The node.
     * @return array What must not change when the activity is hidden.
     */
    private static function shape(array $module): array {
        unset($module['is_visible']);
        $module['files'] = array_map(function (array $item): array {
            unset($item['content']);
            return $item;
        }, self::without_timestamps($module['files']));
        return $module;
    }

    /**
     * Returns items without their modification time.
     *
     * Core writes the module instance's timemodified on every visibility change
     * (core_courseformat\local\cmactions::set_visibility), so a description, page
     * or URL item's time moves when the activity is hidden. The plugin sends what
     * Moodle holds, and Shula's digest gate ignores it.
     *
     * @param array[] $items The items.
     * @return array[] The same items, without time_modified.
     */
    private static function without_timestamps(array $items): array {
        return array_map(function (array $item): array {
            unset($item['time_modified']);
            return $item;
        }, $items);
    }

    /**
     * Hides section 1 of the course, as the course page does.
     *
     * @return void
     */
    private function hide_section_1(): void {
        $section = get_fast_modinfo($this->course->id)->get_section_info(1);
        \core_courseformat\formatactions::section($this->course->id)->set_visibility($section, false);
    }
}
