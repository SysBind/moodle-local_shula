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
 * PHPUnit tests for the payload builder.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2024 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

/**
 * Class payload_builder_test
 *
 * Checks that the payload never carries students' files, and how the
 * builder reads access rules and the opt-out tag.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\payload_builder::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class payload_builder_test extends advanced_testcase {
    /**
     * Modules where students upload files map none of those fileareas.
     *
     * @return void
     */
    public function test_high_risk_modules_are_secured(): void {
        $safeareas = \local_shula\service\payload_builder::get_safe_teacher_fileareas();

        // Forums: never the attachments or posts students upload.
        $this->assertArrayHasKey('mod_forum', $safeareas);
        $this->assertNotContains('attachment', $safeareas['mod_forum'], 'mod_forum must not allow the "attachment" filearea.');
        $this->assertNotContains('post', $safeareas['mod_forum'], 'mod_forum must not allow the "post" filearea.');

        // Assignments: never submissions or feedback.
        $this->assertArrayHasKey('mod_assign', $safeareas);
        $this->assertNotContains('submission_files', $safeareas['mod_assign']);
        $this->assertNotContains('feedback', $safeareas['mod_assign']);

        // Assignments keep the teacher's instructions and their attachments.
        $this->assertContains('introattachment', $safeareas['mod_assign']);
    }

    /**
     * Modules built from students' contributions are left out entirely.
     *
     * @return void
     */
    public function test_student_driven_modules_are_excluded(): void {
        $safeareas = \local_shula\service\payload_builder::get_safe_teacher_fileareas();

        // Wikis, Glossaries, and Databases rely heavily on student-generated content.
        $this->assertArrayNotHasKey('mod_wiki', $safeareas, 'mod_wiki should be excluded to prevent student file leaks.');
        $this->assertArrayNotHasKey('mod_glossary', $safeareas, 'mod_glossary should be excluded.');
        $this->assertArrayNotHasKey('mod_data', $safeareas, 'mod_data should be excluded.');
        $this->assertArrayNotHasKey('mod_workshop', $safeareas, 'mod_workshop should be excluded.');
    }

    /**
     * The allowlist cannot grow silently: supporting a new module means
     * updating this count, after checking the module sends no student files.
     *
     * @return void
     */
    public function test_allowlist_size_is_locked(): void {
        $safeareas = \local_shula\service\payload_builder::get_safe_teacher_fileareas();

        $this->assertCount(
            12,
            $safeareas,
            'The number of allowed modules has changed. If this is intentional, check that the new module '
                . 'sends no student data, then update this test.'
        );
    }

    /**
     * The unlock date is read from a date condition inside a group.
     *
     * @return void
     */
    public function test_extract_unlock_date_handles_nested_rules(): void {
        $json = '{"op":"&","c":[{"type": "date", "d":">=", "t":1700000000}]}';

        $method = new \ReflectionMethod(\local_shula\service\payload_builder::class, 'extract_unlock_date');
        $method->setAccessible(true);
        $result = $method->invoke(null, $json);

        $this->assertSame(1700000000, $result);
    }

    /**
     * A rule that is not JSON has no unlock date.
     *
     * @return void
     */
    public function test_extract_unlock_date_returns_null_on_invalid_json(): void {
        $method = new \ReflectionMethod(\local_shula\service\payload_builder::class, 'extract_unlock_date');
        $method->setAccessible(true);
        $result = $method->invoke(null, 'not json');

        $this->assertNull($result);
    }

    /**
     * A module with the opt-out tag is sent flagged and without its items.
     *
     * @return void
     */
    public function test_no_shula_tag_excludes_files(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        // Tag the page with the default opt-out tag.
        \core_tag_tag::set_item_tags('core', 'course_modules', $page->cmid, \context_module::instance($page->cmid), ['no-shula']);

        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->cms[$page->cmid];

        $result = \local_shula\service\payload_builder::build_module_item($cm);

        $this->assertTrue($result['ai_restricted']);
        $this->assertEmpty($result['files']);
    }

    /**
     * File items expose their content hash for signed media links.
     *
     * @return void
     */
    public function test_file_items_include_content_hash(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $resource = $this->getDataGenerator()->create_module('resource', [
            'course' => $course->id,
            'name' => 'Course video',
        ]);
        $context = \context_module::instance($resource->cmid);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_resource',
            'filearea' => 'content',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'video.mp4',
        ], 'course video bytes');

        $modinfo = get_fast_modinfo($course);
        $items = \local_shula\service\payload_builder::build_file_items_from_cm($modinfo->get_cm($resource->cmid));

        $this->assertCount(1, $items);
        $this->assertSame($file->get_contenthash(), $items[0]['content_hash']);
    }
}
