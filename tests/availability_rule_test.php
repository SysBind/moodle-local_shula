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
 * Tests for the access rule the plugin sends to Shula.
 *
 * Shula reads a rule's shape and its date conditions and nothing else, while
 * a profile condition carries the value it tests: an email address, a name,
 * an ID number. The cases live in fixtures/availability_rules.json, which
 * Shula's own tests read too: there, each rule as sent must give the same
 * result as the rule in full.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\payload_builder;

/**
 * Class availability_rule_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\payload_builder::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class availability_rule_test extends advanced_testcase {
    /** @var string The email address the restrictions in the fixture test. */
    private const STUDENT_EMAIL = 'student@example.com';

    /**
     * The cases both suites share.
     *
     * @return array[] One entry per case, keyed by its name.
     */
    public static function shared_cases(): array {
        $cases = [];
        foreach (self::read_fixture() as $case) {
            $cases[$case['name']] = [$case];
        }
        return $cases;
    }

    /**
     * Rules Moodle never writes, which must still send nothing they hold.
     *
     * @return array[] The stored value, by description.
     */
    public static function unparseable_rules(): array {
        return [
            'an empty string'  => [''],
            'not JSON'         => ['not json'],
            'a list'           => ['[{"type":"profile","op":"isequalto","sf":"email","v":"student@example.com"}]'],
            'an empty object'  => ['{}'],
        ];
    }

    /**
     * Each rule goes to Shula as its shape and its dates, exactly.
     *
     * @param array $case The case.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shared_cases')]
    public function test_a_rule_is_sent_as_its_shape_and_dates(array $case): void {
        $this->assertSame($case['sent'], payload_builder::build_availability_rule(self::stored($case['rule'])));
    }

    /**
     * No condition sends more than its type, and a date no more than itself.
     *
     * Holds whatever the fixture says, so a case added later cannot pin a
     * leak into place.
     *
     * @param array $case The case.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shared_cases')]
    public function test_no_condition_sends_more_than_its_type(array $case): void {
        $sent = payload_builder::build_availability_rule(self::stored($case['rule']));

        if ($case['rule'] === null) {
            $this->assertNull($sent);
            return;
        }
        $this->assertIsArray($sent);
        self::assert_shape_and_dates_only($sent);
        $this->assertStringNotContainsString(self::STUDENT_EMAIL, json_encode($sent));
    }

    /**
     * unlock_date is still read from the full rule, and finds the same date.
     *
     * @param array $case The case.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('shared_cases')]
    public function test_unlock_date_still_comes_from_the_full_rule(array $case): void {
        $method = new \ReflectionMethod(payload_builder::class, 'extract_unlock_date');

        $this->assertSame($case['unlock_date'], $method->invoke(null, self::stored($case['rule'])));
    }

    /**
     * A stored value that is not a rule is sent as no rule.
     *
     * @param string $stored The availability column.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unparseable_rules')]
    public function test_a_value_that_is_not_a_rule_is_sent_as_none(string $stored): void {
        $this->assertNull(payload_builder::build_availability_rule($stored));
    }

    /**
     * A child that is neither a condition nor a group keeps its slot and sends nothing.
     *
     * The slot stays so the children and their show flags still line up.
     *
     * @return void
     */
    public function test_a_child_that_is_not_an_object_sends_nothing(): void {
        $stored = json_encode(['op' => '&', 'c' => [self::STUDENT_EMAIL], 'showc' => [true]]);

        $this->assertSame(
            ['op' => '&', 'c' => [[]], 'showc' => [true]],
            payload_builder::build_availability_rule($stored)
        );
    }

    /**
     * A section and an activity send the trimmed rule, with the date from the full one.
     *
     * @return void
     */
    public function test_a_section_and_an_activity_send_the_trimmed_rule(): void {
        global $DB;
        $this->resetAfterTest();

        $case = self::case_named('a shown date, an email address and a group');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 1]);
        $page = $generator->create_module('page', ['course' => $course->id, 'section' => 1]);
        $DB->set_field(
            'course_sections',
            'availability',
            json_encode($case['rule']),
            ['course' => $course->id, 'section' => 1]
        );
        $DB->set_field('course_modules', 'availability', json_encode($case['rule']), ['id' => $page->cmid]);
        rebuild_course_cache($course->id, true);

        $modinfo = get_fast_modinfo($course->id);
        $section = payload_builder::build_section_item($modinfo->get_section_info(1), $modinfo, true);

        $this->assertSame($case['sent'], $section['availability_rule']);
        $this->assertSame($case['unlock_date'], $section['unlock_date']);
        $this->assertCount(1, $section['modules']);
        $this->assertSame($case['sent'], $section['modules'][0]['availability_rule']);
        $this->assertSame($case['unlock_date'], $section['modules'][0]['unlock_date']);
        $this->assertStringNotContainsString(self::STUDENT_EMAIL, json_encode($section));
    }

    /**
     * Reads the cases both suites share.
     *
     * @return array[] The cases, in file order.
     */
    private static function read_fixture(): array {
        $json = file_get_contents(__DIR__ . '/fixtures/availability_rules.json');
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR)['cases'];
    }

    /**
     * Returns one shared case by name.
     *
     * @param string $name The case's name.
     * @return array The case.
     */
    private static function case_named(string $name): array {
        foreach (self::read_fixture() as $case) {
            if ($case['name'] === $name) {
                return $case;
            }
        }
        throw new \coding_exception("No shared access-rule case is named '{$name}'.");
    }

    /**
     * Returns a rule as Moodle's availability column holds it.
     *
     * @param array|null $rule The rule, or null for none.
     * @return string|null The stored value.
     */
    private static function stored(?array $rule): ?string {
        return $rule === null ? null : json_encode($rule);
    }

    /**
     * Asserts that a rule as sent holds only groups and conditions' types and dates.
     *
     * A node with a type is a condition, as core decides it
     * (core_availability\tree::__construct); anything else is a group.
     *
     * @param array $node The rule, or one of its nodes.
     * @return void
     */
    private static function assert_shape_and_dates_only(array $node): void {
        if (array_key_exists('type', $node)) {
            $allowed = $node['type'] === 'date' ? ['type', 'd', 't'] : ['type'];
            self::assertSame(
                [],
                array_values(array_diff(array_keys($node), $allowed)),
                'A condition sent more than its type: ' . json_encode($node)
            );
            return;
        }
        self::assertSame(
            [],
            array_values(array_diff(array_keys($node), ['op', 'c', 'show', 'showc'])),
            'A group sent more than its shape: ' . json_encode($node)
        );
        foreach ($node['c'] ?? [] as $child) {
            self::assertIsArray($child);
            self::assert_shape_and_dates_only($child);
        }
    }
}
