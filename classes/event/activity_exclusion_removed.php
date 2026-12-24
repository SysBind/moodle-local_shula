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
 * Event: activity included in shula ai again.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

/**
 * Class activity_exclusion_removed
 *
 * An activity exclusion was removed.
 *
 * @property-read array $other {
 *      - modname
 * }
 */
class activity_exclusion_removed extends shula_event {
    /**
     * Sets the basic properties of the event.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'course_modules';
    }

    /**
     * Returns the keys this event's other data must carry, with their kind.
     *
     * @return array<string, string|string[]> The keys and their kinds.
     */
    protected static function other_keys(): array {
        return [
            'modname' => 'modname',
        ];
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string The name.
     */
    public static function get_name() {
        return get_string('event_activity_exclusion_removed', 'local_shula');
    }

    /**
     * Returns a description of what happened, with ids only.
     *
     * @return string The description.
     */
    public function get_description() {
        return "The user with id '{$this->userid}' included the activity with course module id " .
            "'{$this->contextinstanceid}' ({$this->other['modname']}) in Shula AI again.";
    }

    /**
     * Returns the page the event is about.
     *
     * @return \moodle_url The URL.
     */
    public function get_url() {
        return new \moodle_url('/course/modedit.php', ['update' => $this->contextinstanceid]);
    }

    /**
     * Returns the restore mapping of the object id.
     *
     * The course module maps to the restored one.
     *
     * @return array|int The mapping.
     */
    public static function get_objectid_mapping() {
        return ['db' => 'course_modules', 'restore' => 'course_module'];
    }
}
