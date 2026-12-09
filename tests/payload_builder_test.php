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
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\managed_module;
use local_shula\service\payload_builder;
use local_shula\tests\fixtures\builds_layout_course;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/builds_layout_course.php');

/**
 * Class payload_builder_test
 *
 * Checks that the payload never carries students' files, how the builder
 * reads access rules and the opt-out tag, and the exact items it builds.
 *
 * @group local_shula
 * @covers \local_shula\service\payload_builder
 */
final class payload_builder_test extends advanced_testcase {
    use builds_layout_course;

    /** @var string A date restriction, as Moodle stores it. */
    private const DATE_RULE = '{"op":"&","c":[{"type":"date","d":">=","t":1900000000}],"showc":[true]}';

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
     * A course's language overrides the site language only when it is set.
     *
     * @dataProvider course_language_provider
     * @param string $courselang The course's stored language.
     * @param string $sitelang The site's default language.
     * @param string $expected The language sent to Shula.
     * @return void
     */
    public function test_course_language_uses_the_configured_fallbacks(
        string $courselang,
        string $sitelang,
        string $expected
    ): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $course->lang = $courselang;
        $CFG->lang = $sitelang;

        $this->assertSame($expected, payload_builder::build_course_item($course)['lang']);
    }

    /**
     * Supplies explicit languages and the two forms of an unset course language.
     *
     * @return array The course language, site language and expected payload language.
     */
    public static function course_language_provider(): array {
        return [
            'course override' => ['fr', 'en', 'fr'],
            'empty course language' => ['', 'es', 'es'],
            'legacy null string' => ['null', 'es', 'es'],
            'empty site language' => ['', '', 'en'],
            'both defaults unset' => ['null', '', 'en'],
        ];
    }

    /**
     * Clearing the configured opt-out tag still protects activities tagged no-shula.
     *
     * @return void
     */
    public function test_an_empty_opt_out_setting_uses_the_default_tag(): void {
        $this->resetAfterTest();
        set_config('shula_opt_out_tag', '', 'local_shula');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'content' => '<p>Private teaching material.</p>',
        ]);
        \core_tag_tag::set_item_tags('core', 'course_modules', $page->cmid, \context_module::instance($page->cmid), ['no-shula']);

        $modinfo = get_fast_modinfo($course);
        $result = payload_builder::build_module_item($modinfo->get_cm($page->cmid));

        $this->assertTrue($result['ai_restricted']);
        $this->assertSame([], $result['files']);
        $this->assertSame(0, $result['files_count']);
        $this->assertSame(0, $result['files_size']);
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
     * A page, a file and an External tool are each sent with exactly these
     * keys and values, in this order.
     *
     * @return void
     */
    public function test_module_items_are_built_exactly(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->configure_plugin();
        $layout = $this->create_layout_course();
        $modinfo = get_fast_modinfo($layout->course);

        $page = $DB->get_record('page', ['id' => $layout->page->id], '*', MUST_EXIST);
        $this->assertSame([
            'course_module_id'  => (int)$layout->page->cmid,
            'instance_id'       => (int)$page->id,
            'name'              => 'Reading',
            'modname'           => 'page',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'ai_restricted'     => false,
            'shula_managed'     => false,
            'availability_rule' => null,
            'files_count'       => 2,
            'files_size'        => 37,
            'files'             => [
                self::text_item($page, 'description', 'Reading (Description)', 'Read this first.'),
                self::text_item($page, 'page', 'Reading', '<p>The page text.</p>'),
            ],
        ], payload_builder::build_module_item($modinfo->get_cm($layout->page->cmid)));

        $resource = $DB->get_record('resource', ['id' => $layout->file->id], '*', MUST_EXIST);
        $stored = $DB->get_record_select(
            'files',
            "contextid = :contextid AND component = 'mod_resource' AND filearea = 'content' AND filename <> '.'",
            ['contextid' => \context_module::instance($layout->file->cmid)->id],
            '*',
            MUST_EXIST
        );
        $this->assertSame([
            'course_module_id'  => (int)$layout->file->cmid,
            'instance_id'       => (int)$resource->id,
            'name'              => 'Slides',
            'modname'           => 'resource',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'ai_restricted'     => false,
            'shula_managed'     => false,
            'availability_rule' => null,
            'files_count'       => 2,
            'files_size'        => (int)$stored->filesize + 19,
            'files'             => [
                [
                    'item_id'       => (int)$stored->id,
                    'type'          => 'file',
                    'name'          => $stored->filename,
                    'fileurl'       => $CFG->wwwroot . '/webservice/pluginfile.php/' . $stored->contextid
                        . '/mod_resource/content/' . $stored->itemid . '/' . $stored->filename,
                    'mime_type'     => $stored->mimetype,
                    'file_size'     => (int)$stored->filesize,
                    'content_hash'  => $stored->contenthash,
                    'time_created'  => (int)$stored->timecreated,
                    'time_modified' => (int)$stored->timemodified,
                    'license'       => $stored->license,
                ],
                self::text_item($resource, 'description', 'Slides (Description)', 'The lecture slides.'),
            ],
        ], payload_builder::build_module_item($modinfo->get_cm($layout->file->cmid)));

        $tool = $DB->get_record('lti', ['id' => $layout->tool->id], '*', MUST_EXIST);
        $this->assertSame([
            'course_module_id'  => (int)$layout->tool->cmid,
            'instance_id'       => (int)$tool->id,
            'name'              => 'Ask Shula',
            'modname'           => 'lti',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'ai_restricted'     => false,
            'shula_managed'     => false,
            'availability_rule' => null,
            'files_count'       => 2,
            'files_size'        => 15,
            'files'             => [
                self::text_item($tool, 'description', 'Ask Shula (Description)', 'Open the tutor.'),
                [
                    'item_id'       => (int)$tool->id,
                    'type'          => 'lti',
                    'name'          => 'Ask Shula',
                    'time_created'  => (int)$tool->timecreated,
                    'time_modified' => (int)$tool->timemodified,
                    'mime_type'     => 'url',
                    'file_size'     => 0,
                    'fileurl'       => 'https://shula.example.com/lti/launch',
                    'content'       => null,
                    'license'       => null,
                ],
            ],
        ], payload_builder::build_module_item($modinfo->get_cm($layout->tool->cmid)));
        // An External tool has no teacher file areas, and the builder says so.
        $this->assertDebuggingCalled();
    }

    /**
     * A tagged page, a page Shula published and a hidden page with a date
     * restriction are each sent with exactly these flags, and the first two
     * without any item.
     *
     * @return void
     */
    public function test_flagged_module_items_are_built_exactly(): void {
        global $DB;

        $this->resetAfterTest();
        $this->configure_plugin();
        $layout = $this->create_layout_course();
        $generator = $this->getDataGenerator();
        $insection = [
            'course'  => $layout->course->id,
            'section' => 2,
            'intro'   => 'Intro text.',
            'content' => '<p>Text.</p>',
        ];

        $tagged = $generator->create_module('page', $insection + ['name' => 'Exam answers']);
        \core_tag_tag::set_item_tags(
            'core',
            'course_modules',
            $tagged->cmid,
            \context_module::instance($tagged->cmid),
            ['no-shula']
        );
        $published = $generator->create_module('page', $insection + [
            'name'     => 'Concept map',
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
        ]);
        $hidden = $generator->create_module('page', $insection + ['name' => 'Next week', 'visible' => 0]);
        $DB->set_field('course_modules', 'availability', self::DATE_RULE, ['id' => $hidden->cmid]);
        rebuild_course_cache($layout->course->id, true);
        $modinfo = get_fast_modinfo($layout->course->id);

        $bare = ['files_count' => 0, 'files_size' => 0, 'files' => []];
        $this->assertSame([
            'course_module_id'  => (int)$tagged->cmid,
            'instance_id'       => (int)$tagged->id,
            'name'              => 'Exam answers',
            'modname'           => 'page',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'ai_restricted'     => true,
            'shula_managed'     => false,
            'availability_rule' => null,
        ] + $bare, payload_builder::build_module_item($modinfo->get_cm($tagged->cmid)));

        $this->assertSame([
            'course_module_id'  => (int)$published->cmid,
            'instance_id'       => (int)$published->id,
            'name'              => 'Concept map',
            'modname'           => 'page',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'ai_restricted'     => false,
            'shula_managed'     => true,
            'availability_rule' => null,
        ] + $bare, payload_builder::build_module_item($modinfo->get_cm($published->cmid)));

        $page = $DB->get_record('page', ['id' => $hidden->id], '*', MUST_EXIST);
        $this->assertSame([
            'course_module_id'  => (int)$hidden->cmid,
            'instance_id'       => (int)$hidden->id,
            'name'              => 'Next week',
            'modname'           => 'page',
            'is_visible'        => 0,
            'unlock_date'       => 1900000000,
            'ai_restricted'     => false,
            'shula_managed'     => false,
            'availability_rule' => [
                'op'    => '&',
                'c'     => [['type' => 'date', 'd' => '>=', 't' => 1900000000]],
                'showc' => [true],
            ],
            'files_count'       => 2,
            'files_size'        => 23,
            'files'             => [
                array_replace(
                    self::text_item($page, 'description', 'Next week (Description)', 'Intro text.'),
                    ['content' => null]
                ),
                array_replace(self::text_item($page, 'page', 'Next week', '<p>Text.</p>'), ['content' => null]),
            ],
        ], payload_builder::build_module_item($modinfo->get_cm($hidden->cmid)));
    }

    /**
     * A section is sent with exactly these keys and values, in this order,
     * with its activities in their order or without them.
     *
     * @return void
     */
    public function test_section_items_are_built_exactly(): void {
        global $DB;

        $this->resetAfterTest();
        $this->configure_plugin();
        $layout = $this->create_layout_course();
        $section = $this->section_record((int)$layout->course->id, 3);
        $DB->update_record('course_sections', (object)[
            'id'           => $section->id,
            'name'         => 'Week 3',
            'summary'      => '<p>Derivatives.</p>',
            'visible'      => 0,
            'availability' => self::DATE_RULE,
        ]);
        rebuild_course_cache($layout->course->id, true);
        $modinfo = get_fast_modinfo($layout->course->id);

        $expected = [
            'moodle_section_id' => (int)$section->id,
            'section_number'    => 3,
            'name'              => 'Week 3',
            'summary'           => '<p>Derivatives.</p>',
            'is_visible'        => 0,
            'unlock_date'       => 1900000000,
            'availability_rule' => [
                'op'    => '&',
                'c'     => [['type' => 'date', 'd' => '>=', 't' => 1900000000]],
                'showc' => [true],
            ],
            'modules'           => [],
        ];
        $this->assertSame(
            $expected,
            payload_builder::build_section_item($modinfo->get_section_info(3), $modinfo, false)
        );

        $withmodules = payload_builder::build_section_item($modinfo->get_section_info(3), $modinfo, true);
        $modules = [];
        foreach ([$layout->page, $layout->file, $layout->tool] as $activity) {
            $modules[] = payload_builder::build_module_item($modinfo->get_cm($activity->cmid));
        }
        $this->assertSame(['modules' => $modules] + $expected, ['modules' => $withmodules['modules']] + $withmodules);
        $this->assertSame(array_keys($expected), array_keys($withmodules));
        $this->assertSame(
            [(int)$layout->page->cmid, (int)$layout->file->cmid, (int)$layout->tool->cmid],
            array_column($withmodules['modules'], 'course_module_id')
        );
        // The section's External tool has no teacher file areas.
        $this->assertDebuggingCalledCount(2);

        // An empty section has an empty list, whichever way it is asked for.
        $empty = payload_builder::build_section_item($modinfo->get_section_info(4), $modinfo, true);
        $this->assertSame([], $empty['modules']);
        $this->assertSame(4, $empty['section_number']);
        $this->assertSame(1, $empty['is_visible']);
        $this->assertNull($empty['unlock_date']);
    }

    /**
     * Builds the item a description, page or label text is sent as.
     *
     * @param \stdClass $instance The activity's own record.
     * @param string    $type     The item type.
     * @param string    $name     The item name.
     * @param string    $text     The text.
     * @return array The item.
     */
    private static function text_item(\stdClass $instance, string $type, string $name, string $text): array {
        return [
            'item_id'       => (int)$instance->id,
            'type'          => $type,
            'name'          => $name,
            'time_created'  => isset($instance->timecreated) ? (int)$instance->timecreated : 0,
            'time_modified' => (int)$instance->timemodified,
            'mime_type'     => 'text/html',
            'file_size'     => strlen($text),
            'fileurl'       => null,
            'content'       => $text,
            'license'       => null,
        ];
    }

    /**
     * The deletion item names the course and nothing else, with defaults for
     * a record missing the optional fields.
     *
     * @return void
     */
    public function test_the_deletion_item_names_the_course_only(): void {
        $full = (object)['id' => '7', 'shortname' => 'BIO1', 'idnumber' => 'B-1', 'category' => '3',
            'fullname' => 'Biology', 'summary' => 'Not sent'];
        $this->assertSame(
            ['moodle_course_id' => 7, 'shortname' => 'BIO1', 'idnumber' => 'B-1', 'categoryid' => 3],
            \local_shula\service\payload_builder::build_deletion_item($full)
        );

        $bare = (object)['id' => 8];
        $this->assertSame(
            ['moodle_course_id' => 8, 'shortname' => '', 'idnumber' => '', 'categoryid' => 0],
            \local_shula\service\payload_builder::build_deletion_item($bare)
        );
    }
}
