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
 * Event: shula ai course state not delivered.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

/**
 * Class course_state_send_failed
 *
 * Shula refused the state of a course, or did not answer; the HTTP status is 0 when no response arrived.
 *
 * @property-read array $other {
 *      - state
 *      - httpstatus
 * }
 */
class course_state_send_failed extends shula_event {
    /**
     * Sets the basic properties of the event.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'course';
    }

    /**
     * Returns the keys this event's other data must carry, with their kind.
     *
     * @return array<string, string|string[]> The keys and their kinds.
     */
    protected static function other_keys(): array {
        return [
            'state' => ['enabled', 'disabled'],
            'httpstatus' => 'int',
        ];
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string The name.
     */
    public static function get_name() {
        return get_string('event_course_state_send_failed', 'local_shula');
    }

    /**
     * Returns a description of what happened, with ids only.
     *
     * @return string The description.
     */
    public function get_description() {
        return "Shula AI did not accept the state ({$this->other['state']}) of the course with id " .
            "'{$this->courseid}' (HTTP status {$this->other['httpstatus']}).";
    }

    /**
     * Returns the page the event is about.
     *
     * @return \moodle_url The URL.
     */
    public function get_url() {
        return new \moodle_url('/course/edit.php', ['id' => $this->courseid]);
    }

    /**
     * Returns the restore mapping of the object id.
     *
     * The course maps to the restored course.
     *
     * @return array|int The mapping.
     */
    public static function get_objectid_mapping() {
        return ['db' => 'course', 'restore' => 'course'];
    }
}
