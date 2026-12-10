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
 * Tests for the upgrade helpers.
 *
 * Publication prohibited every role holding its capabilities from editing the
 * books and page it published, and nothing but the plugin would
 * ever lift that. The upgrade that removes publication lifts it first, and
 * touches no override publication did not set.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/shula/db/upgradelib.php');

/**
 * Class upgradelib_test
 */
#[\PHPUnit\Framework\Attributes\CoversFunction('local_shula_release_published_modules')]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class upgradelib_test extends advanced_testcase {
    /**
     * The published modules are released, and no other override moves.
     *
     * @return void
     */
    public function test_published_modules_are_released_and_nothing_else(): void {
        global $DB;
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $book = $generator->create_module('book', ['course' => $course->id, 'idnumber' => 'shula:abc:concepts']);
        $gate = $generator->create_module('page', ['course' => $course->id, 'idnumber' => 'shula:abc:gate']);
        $own = $generator->create_module('page', ['course' => $course->id, 'idnumber' => 'reading-1']);
        $bookcontext = \context_module::instance($book->cmid);
        $gatecontext = \context_module::instance($gate->cmid);
        $owncontext = \context_module::instance($own->cmid);
        $teacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $managerrole = (int)$DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $assistantrole = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);

        // What publication set (capability_manager, plugin 1.3 and 1.4): a
        // prohibition on its capabilities for each role holding them.
        foreach ([$teacherrole, $managerrole] as $roleid) {
            assign_capability('mod/book:edit', CAP_PROHIBIT, $roleid, $bookcontext->id, true);
            assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $bookcontext->id, true);
            assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $gatecontext->id, true);
        }
        // What publication never set: a prohibition on an ordinary page, one on
        // another capability of a published page, and an allow on its own.
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $teacherrole, $owncontext->id, true);
        assign_capability('mod/page:addinstance', CAP_PROHIBIT, $teacherrole, $gatecontext->id, true);
        assign_capability('moodle/course:manageactivities', CAP_ALLOW, $assistantrole, $gatecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(has_capability('moodle/course:manageactivities', $gatecontext, $teacher));

        $released = local_shula_release_published_modules();

        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(
            has_capability('moodle/course:manageactivities', $bookcontext, $teacher),
            'The teacher is still locked out of the published book.'
        );
        $this->assertTrue(has_capability('mod/book:edit', $bookcontext, $teacher));
        $this->assertTrue(
            has_capability('moodle/course:manageactivities', $gatecontext, $teacher),
            'The teacher is still locked out of the published page.'
        );
        $this->assertSame(0, $DB->count_records_select(
            'role_capabilities',
            'contextid IN (?, ?) AND roleid = ? AND permission = ?',
            [$bookcontext->id, $gatecontext->id, $managerrole, CAP_PROHIBIT]
        ), 'Managers are still locked out.');
        $this->assertFalse(
            has_capability('moodle/course:manageactivities', $owncontext, $teacher),
            'A prohibition publication did not set was lifted.'
        );
        $this->assertTrue(
            $DB->record_exists('role_capabilities', ['contextid' => $gatecontext->id,
            'roleid' => $teacherrole, 'capability' => 'mod/page:addinstance', 'permission' => CAP_PROHIBIT]),
            'A prohibition on another capability was lifted.'
        );
        $this->assertTrue(
            $DB->record_exists('role_capabilities', ['contextid' => $gatecontext->id,
            'roleid' => $assistantrole, 'capability' => 'moodle/course:manageactivities', 'permission' => CAP_ALLOW]),
            'An allow on a published page was removed.'
        );
        $this->assertSame(6, $released);
    }

    /**
     * A site that never published has nothing to release.
     *
     * @return void
     */
    public function test_a_site_that_never_published_releases_nothing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $this->assertSame(0, local_shula_release_published_modules());
    }
}
