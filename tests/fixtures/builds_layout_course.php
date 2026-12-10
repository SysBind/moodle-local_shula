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
 * A trait for tests that need a Shula course with a known layout.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\fixtures;

use local_shula\service\course_registry;

/**
 * Configures the plugin and builds a Shula course with a known layout.
 */
trait builds_layout_course {
    /**
     * Configures every setting the plugin needs before it sends anything.
     *
     * @return void
     */
    protected function configure_plugin(): void {
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_webhook_secret', 'test_secret', 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.example.com/api/v1/webhook/moodle/', 'local_shula');
        set_config('shula_lti_identifier', 'shula.example.com', 'local_shula');
    }

    /**
     * Builds a topics course with sections 0 to 4 that Shula knows.
     *
     * Section 1 holds a Shula tool. Section 3 holds, in this order, a page, a
     * file and a second Shula tool.
     *
     * @return \stdClass The course record under 'course', and the generator's
     *                   records for the activities under 'firsttool', 'page',
     *                   'file' and 'tool', each with its cmid.
     */
    protected function create_layout_course(): \stdClass {
        global $DB;

        // The resource generator stores its file as the current user.
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['format' => 'topics', 'numsections' => 4]);

        $layout = new \stdClass();
        $layout->firsttool = $this->create_shula_tool((int)$course->id, 1);
        $layout->page = $generator->create_module('page', [
            'course'  => $course->id,
            'section' => 3,
            'name'    => 'Reading',
            'intro'   => 'Read this first.',
            'content' => '<p>The page text.</p>',
        ]);
        $layout->file = $generator->create_module('resource', [
            'course'  => $course->id,
            'section' => 3,
            'name'    => 'Slides',
            'intro'   => 'The lecture slides.',
        ]);
        $layout->tool = $this->create_shula_tool((int)$course->id, 3);

        course_registry::remember((int)$course->id);

        // Re-read: adding the activities moved the course's cache revision.
        $layout->course = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        return $layout;
    }

    /**
     * Adds an External tool on the configured Shula host to a course section.
     *
     * @param int $courseid The course id.
     * @param int $section  The section number.
     * @return \stdClass The generator's record for the tool, with its cmid.
     */
    protected function create_shula_tool(int $courseid, int $section): \stdClass {
        return $this->getDataGenerator()->create_module('lti', [
            'course'  => $courseid,
            'section' => $section,
            'name'    => 'Ask Shula',
            'intro'   => 'Open the tutor.',
            'toolurl' => 'https://shula.example.com/lti/launch',
        ]);
    }

    /**
     * Returns the section record of a course by its number.
     *
     * @param int $courseid The course id.
     * @param int $number   The section number.
     * @return \stdClass The course_sections record.
     */
    protected function section_record(int $courseid, int $number): \stdClass {
        global $DB;
        return $DB->get_record('course_sections', ['course' => $courseid, 'section' => $number], '*', MUST_EXIST);
    }
}
