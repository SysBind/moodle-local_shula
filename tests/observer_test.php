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
 * Tests for the observer's check that a course uses Shula.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use ReflectionMethod;

/**
 * Tests for the observer's check that a course uses Shula.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\observer::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class observer_test extends advanced_testcase {
    /**
     * Clears the observer's per-request cache of Shula-active courses.
     *
     * Course ids repeat once the database resets between tests, so an answer
     * another test left cached would stand in for this test's course.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        (new \ReflectionProperty(\local_shula\observer::class, 'activecoursecache'))->setValue(null, []);
    }

    /**
     * The answer for a course is cached for the rest of the request.
     *
     * @return void
     */
    public function test_active_check_caches_result(): void {
        $this->resetAfterTest();
        // Shula AI is off by default: these tests run in a category where it is on.
        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');
        \local_shula\service\category_state::reset_caches();
        $course = $this->getDataGenerator()->create_course();
        set_config('shula_lti_identifier', 'shula', 'local_shula');

        $method = new ReflectionMethod(\local_shula\observer::class, 'is_shula_active_in_course');
        $method->setAccessible(true);

        // The first call reads the database, the second the cache.
        $result1 = $method->invoke(null, $course->id);
        $result2 = $method->invoke(null, $course->id);

        $this->assertFalse($result1);
        $this->assertSame($result1, $result2);
    }

    /**
     * A stored value that is not a host matches nothing, even in a course whose
     * tool is on the host it names.
     *
     * The settings page refuses such a value; this is one stored from the
     * command line, or left by plugin 1.4, which matched it as a fragment of
     * the tool's URL.
     *
     * @return void
     */
    public function test_a_stored_value_that_is_not_a_host_matches_nothing(): void {
        $this->resetAfterTest();
        // Shula AI is off by default: these tests run in a category where it is on.
        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');
        \local_shula\service\category_state::reset_caches();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);

        $method = new ReflectionMethod(\local_shula\observer::class, 'is_shula_active_in_course');
        $method->setAccessible(true);

        foreach (['%', 'https://shula-ai.com', 'shula-ai.com/lti'] as $stored) {
            set_config('shula_lti_identifier', $stored, 'local_shula');
            $this->assertFalse($method->invoke(null, $course->id, true), $stored);
        }

        // The host itself still matches.
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $this->assertTrue($method->invoke(null, $course->id, true));
    }
}
