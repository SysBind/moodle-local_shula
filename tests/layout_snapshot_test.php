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
 * Tests for the layout snapshot: what it lists, and what its fingerprint follows.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\layout_snapshot;
use local_shula\service\managed_module;
use local_shula\service\payload_builder;
use local_shula\tests\fixtures\builds_layout_course;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/builds_layout_course.php');

/**
 * Class layout_snapshot_test
 *
 * @group local_shula
 * @covers \local_shula\service\layout_snapshot
 * @covers \local_shula\service\payload_builder
 */
final class layout_snapshot_test extends advanced_testcase {
    use builds_layout_course;

    /** @var string[] The keys of a section, in the order they are sent. */
    private const SECTION_KEYS = [
        'moodle_section_id', 'section_number', 'name', 'summary', 'is_visible', 'unlock_date', 'modules',
    ];

    /** @var string[] The keys of an activity, in the order they are sent. */
    private const MODULE_KEYS = [
        'course_module_id', 'visual_sequence', 'is_visible', 'unlock_date', 'ai_restricted', 'shula_managed',
    ];

    /** @var string[] What an activity's own webhook and the snapshot both say about it. */
    private const SHARED_MODULE_KEYS = ['is_visible', 'unlock_date', 'ai_restricted', 'shula_managed'];

    /** @var string A date restriction, as Moodle stores it. */
    private const DATE_RULE = '{"op":"&","c":[{"type":"date","d":">=","t":1900000000}],"showc":[true]}';

    /** @var \stdClass The course and its activities. */
    private $layout;

    /**
     * Builds the course.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_plugin();
        $this->layout = $this->create_layout_course();
    }

    /**
     * The fingerprint is the SHA-256 of the placement, written as a JSON list
     * of sections: each its id, its number and its activity ids in order.
     *
     * @return void
     */
    public function test_the_fingerprint_is_the_hash_of_the_placement(): void {
        $sections = [
            self::section(11, 0, [101, 102]),
            self::section(12, 1, []),
            self::section(13, 2, [103]),
        ];

        $fingerprint = layout_snapshot::fingerprint($sections);

        $this->assertSame(hash('sha256', '[[11,0,[101,102]],[12,1,[]],[13,2,[103]]]'), $fingerprint);
        $this->assertSame('1d3dce195e8e7f45ef80301a0db39e99014318ade34ff3da83d7563f66883f2c', $fingerprint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
    }

    /**
     * The fingerprint reads placement and nothing else in a section list.
     *
     * @return void
     */
    public function test_the_fingerprint_reads_nothing_but_placement(): void {
        $plain = [self::section(11, 0, [101, 102])];
        $dressed = [self::section(11, 0, [101, 102])];
        $dressed[0]['name'] = 'Another name';
        $dressed[0]['summary'] = '<p>Another summary.</p>';
        $dressed[0]['is_visible'] = 0;
        $dressed[0]['unlock_date'] = 1900000000;
        $dressed[0]['modules'][0] = array_replace($dressed[0]['modules'][0], [
            'is_visible' => 0, 'unlock_date' => 1900000000, 'ai_restricted' => true, 'shula_managed' => true,
        ]);

        $this->assertSame(layout_snapshot::fingerprint($plain), layout_snapshot::fingerprint($dressed));
        // Ids sent as strings are the same placement.
        $this->assertSame(
            layout_snapshot::fingerprint($plain),
            layout_snapshot::fingerprint([self::section('11', '0', ['101', '102'])])
        );
        $this->assertNotSame(
            layout_snapshot::fingerprint($plain),
            layout_snapshot::fingerprint([self::section(11, 0, [102, 101])])
        );
    }

    /**
     * Adding, removing, moving or reordering an activity or a section changes
     * the fingerprint.
     *
     * @dataProvider placement_change_provider
     * @param string $change The change to make.
     * @return void
     */
    public function test_a_placement_change_changes_the_fingerprint(string $change): void {
        $before = $this->course_fingerprint();
        $course = $this->layout->course;

        switch ($change) {
            case 'moved between sections':
                $this->move($this->layout->page, 4);
                break;
            case 'reordered inside a section':
                $this->move($this->layout->tool, 3, $this->layout->page);
                break;
            case 'section moved':
                $this->assertTrue(move_section_to($course, 3, 1));
                break;
            case 'activity created':
                $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 2]);
                break;
            case 'activity deleted':
                course_delete_module($this->layout->page->cmid);
                break;
            case 'section added':
                course_create_section($course);
                break;
            default:
                $this->fail('Unknown change: ' . $change);
        }

        $this->assertNotSame($before, $this->course_fingerprint());
    }

    /**
     * The changes to where things are.
     *
     * @return array The change by case name.
     */
    public static function placement_change_provider(): array {
        $changes = [
            'moved between sections', 'reordered inside a section', 'section moved',
            'activity created', 'activity deleted', 'section added',
        ];
        return array_combine($changes, array_map(fn(string $change): array => [$change], $changes));
    }

    /**
     * A change that leaves everything where it is leaves the fingerprint.
     *
     * Each of these has its own event, which reports it.
     *
     * @dataProvider other_change_provider
     * @param string $change The change to make.
     * @return void
     */
    public function test_any_other_change_leaves_the_fingerprint(string $change): void {
        global $DB;

        $before = $this->course_fingerprint();
        $beforesections = $this->course_sections();
        $course = $this->layout->course;
        $page = $this->layout->page;

        switch ($change) {
            case 'activity hidden':
                set_coursemodule_visible($page->cmid, 0);
                break;
            case 'section hidden':
                set_section_visible($course->id, 3, 0);
                break;
            case 'activity renamed':
                set_coursemodule_name($page->cmid, 'Reading, second edition');
                break;
            case 'exclusion tag added':
                \core_tag_tag::set_item_tags(
                    'core',
                    'course_modules',
                    $page->cmid,
                    \context_module::instance($page->cmid),
                    ['no-shula']
                );
                break;
            case 'date restriction added':
                $DB->set_field('course_modules', 'availability', self::DATE_RULE, ['id' => $page->cmid]);
                break;
            case 'course hidden':
                $DB->set_field('course', 'visible', 0, ['id' => $course->id]);
                break;
            default:
                $this->fail('Unknown change: ' . $change);
        }
        rebuild_course_cache($course->id, true);

        $this->assertSame($before, $this->course_fingerprint());
        if (!in_array($change, ['activity renamed', 'course hidden'], true)) {
            // The change itself is real, and the snapshot carries it. It
            // carries no activity name and nothing about the course.
            $this->assertNotSame($beforesections, $this->course_sections());
        }
    }

    /**
     * The changes that move nothing.
     *
     * @return array The change by case name.
     */
    public static function other_change_provider(): array {
        $changes = [
            'activity hidden', 'section hidden', 'activity renamed',
            'exclusion tag added', 'date restriction added', 'course hidden',
        ];
        return array_combine($changes, array_map(fn(string $change): array => [$change], $changes));
    }

    /**
     * Every section is listed with exactly its keys, and says about itself
     * what a section webhook says.
     *
     * @return void
     */
    public function test_every_section_is_listed_as_its_own_webhook_describes_it(): void {
        global $DB;

        $courseid = (int)$this->layout->course->id;
        $DB->update_record('course_sections', (object)[
            'id'           => $this->section_record($courseid, 3)->id,
            'name'         => 'Week 3',
            'summary'      => '<p>Derivatives.</p>',
            'availability' => self::DATE_RULE,
        ]);
        set_section_visible($courseid, 2, 0);
        rebuild_course_cache($courseid, true);
        $modinfo = get_fast_modinfo($courseid);

        $sections = layout_snapshot::build_sections($modinfo);

        $this->assertSame([0, 1, 2, 3, 4], array_column($sections, 'section_number'));
        $allsections = array_values($modinfo->get_section_info_all());
        $this->assertCount(count($allsections), $sections);
        foreach ($allsections as $index => $sectioninfo) {
            $section = $sections[$index];
            $this->assertSame(self::SECTION_KEYS, array_keys($section));
            $webhook = payload_builder::build_section_item($sectioninfo, $modinfo, false);
            foreach (array_diff(self::SECTION_KEYS, ['modules']) as $key) {
                $this->assertSame($webhook[$key], $section[$key], "Section {$sectioninfo->section}, {$key}.");
            }
        }

        // A named, dated section, a hidden one and an empty one are all there.
        $this->assertSame('Week 3', $sections[3]['name']);
        $this->assertSame('<p>Derivatives.</p>', $sections[3]['summary']);
        $this->assertSame(1900000000, $sections[3]['unlock_date']);
        $this->assertSame(0, $sections[2]['is_visible']);
        $this->assertSame([], $sections[2]['modules']);
        $this->assertSame([], $sections[4]['modules']);
        $this->assertSame((int)$this->section_record($courseid, 4)->id, $sections[4]['moodle_section_id']);
    }

    /**
     * Every activity is listed under its section, in order, with exactly its
     * keys, and says about itself what its own webhook says.
     *
     * A snapshot that disagreed with the activity's webhook on the exclusion
     * tag would lift the exclusion in Shula.
     *
     * @return void
     */
    public function test_every_activity_is_listed_as_its_own_webhook_describes_it(): void {
        global $DB;

        $course = $this->layout->course;
        $generator = $this->getDataGenerator();
        $tagged = $generator->create_module('page', ['course' => $course->id, 'section' => 2]);
        \core_tag_tag::set_item_tags(
            'core',
            'course_modules',
            $tagged->cmid,
            \context_module::instance($tagged->cmid),
            ['no-shula']
        );
        $published = $generator->create_module('page', [
            'course'   => $course->id,
            'section'  => 2,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
        ]);
        $hidden = $generator->create_module('page', ['course' => $course->id, 'section' => 2, 'visible' => 0]);
        $DB->set_field('course_modules', 'availability', self::DATE_RULE, ['id' => $hidden->cmid]);
        rebuild_course_cache($course->id, true);
        $modinfo = get_fast_modinfo($course->id);

        $sections = layout_snapshot::build_sections($modinfo);

        $listed = 0;
        foreach ($sections as $section) {
            $cmids = array_map('intval', $modinfo->sections[$section['section_number']] ?? []);
            $this->assertSame($cmids, array_column($section['modules'], 'course_module_id'));
            $this->assertSame(
                $cmids === [] ? [] : range(1, count($cmids)),
                array_column($section['modules'], 'visual_sequence')
            );
            foreach ($section['modules'] as $module) {
                $this->assertSame(self::MODULE_KEYS, array_keys($module));
                $webhook = payload_builder::build_module_item($modinfo->get_cm($module['course_module_id']));
                foreach (self::SHARED_MODULE_KEYS as $key) {
                    $this->assertSame($webhook[$key], $module[$key], "Activity {$module['course_module_id']}, {$key}.");
                }
                $listed++;
            }
        }
        // An External tool has no teacher file areas, and the builder says so.
        $this->resetDebugging();
        $this->assertSame(count($modinfo->cms), $listed);
        $this->assertSame(7, $listed);

        $bycmid = array_column($sections[2]['modules'], null, 'course_module_id');
        $this->assertTrue($bycmid[$tagged->cmid]['ai_restricted']);
        $this->assertFalse($bycmid[$tagged->cmid]['shula_managed']);
        $this->assertTrue($bycmid[$published->cmid]['shula_managed']);
        $this->assertFalse($bycmid[$published->cmid]['ai_restricted']);
        $this->assertSame(0, $bycmid[$hidden->cmid]['is_visible']);
        $this->assertSame(1900000000, $bycmid[$hidden->cmid]['unlock_date']);
        $this->assertSame(
            [(int)$this->layout->page->cmid, (int)$this->layout->file->cmid, (int)$this->layout->tool->cmid],
            array_column($sections[3]['modules'], 'course_module_id')
        );
    }

    /**
     * An activity whose own record is gone is listed like any other, for as
     * long as the course cache lists it.
     *
     * The snapshot reads no activity record, so it has all four facts where
     * the activity's webhook can only say the record is missing. Core leaves
     * such an activity out when it next rebuilds the course cache.
     *
     * @return void
     */
    public function test_an_activity_without_its_record_is_still_listed(): void {
        global $DB;

        $page = $this->layout->page;
        \core_tag_tag::set_item_tags(
            'core',
            'course_modules',
            $page->cmid,
            \context_module::instance($page->cmid),
            ['no-shula']
        );
        $modinfo = get_fast_modinfo($this->layout->course->id);
        $DB->delete_records('page', ['id' => $page->id]);

        $sections = layout_snapshot::build_sections($modinfo);

        $bycmid = array_column($sections[3]['modules'], null, 'course_module_id');
        $this->assertArrayHasKey((int)$page->cmid, $bycmid);
        $this->assertSame([
            'course_module_id' => (int)$page->cmid,
            'visual_sequence'  => 1,
            'is_visible'       => 1,
            'unlock_date'      => null,
            'ai_restricted'    => true,
            'shula_managed'    => false,
        ], $bycmid[$page->cmid]);
        $this->assertTrue(payload_builder::build_module_item($modinfo->get_cm($page->cmid))['deleted']);
        $this->assertDebuggingCalled();
    }

    /**
     * Builds a section entry holding the given activities.
     *
     * @param int|string $id      The section id.
     * @param int|string $number  The section number.
     * @param array      $cmids   The ids of its activities, in order.
     * @return array The section, in the snapshot's shape.
     */
    private static function section($id, $number, array $cmids): array {
        $modules = [];
        foreach ($cmids as $index => $cmid) {
            $modules[] = [
                'course_module_id' => $cmid,
                'visual_sequence'  => $index + 1,
                'is_visible'       => 1,
                'unlock_date'      => null,
                'ai_restricted'    => false,
                'shula_managed'    => false,
            ];
        }
        return [
            'moodle_section_id' => $id,
            'section_number'    => $number,
            'name'              => null,
            'summary'           => '',
            'is_visible'        => 1,
            'unlock_date'       => null,
            'modules'           => $modules,
        ];
    }

    /**
     * Moves an activity to a section, as dragging it on the course page does.
     *
     * @param \stdClass      $activity The generator's record for the activity.
     * @param int            $number   The number of the section to move it to.
     * @param \stdClass|null $before   The activity to place it before; at the end if none.
     * @return void
     */
    private function move(\stdClass $activity, int $number, ?\stdClass $before = null): void {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $beforecm = $before ? $DB->get_record('course_modules', ['id' => $before->cmid], '*', MUST_EXIST) : null;
        moveto_module($cm, $this->section_record((int)$cm->course, $number), $beforecm);
    }

    /**
     * Builds the course's sections as they are now.
     *
     * @return array[] The sections.
     */
    private function course_sections(): array {
        return layout_snapshot::build_sections(get_fast_modinfo($this->layout->course->id));
    }

    /**
     * Fingerprints the course's layout as it is now.
     *
     * @return string The fingerprint.
     */
    private function course_fingerprint(): string {
        return layout_snapshot::fingerprint($this->course_sections());
    }
}
