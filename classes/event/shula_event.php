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
 * Base class of the plugin's Shula AI switch events.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

/**
 * Class shula_event
 *
 * Every Shula AI switch event is an administrative or teaching configuration
 * action (LEVEL_OTHER). Its other data holds ids, enumerations, counts and
 * integer HTTP statuses only: never a secret, token, address or payload.
 * Each event lists the keys it allows, and validation refuses any other.
 */
abstract class shula_event extends \core\event\base {
    /**
     * Returns the keys this event's other data must carry, with their kind.
     *
     * A kind is 'int', 'bool', 'modname' (an activity module name), or a
     * list of the allowed string values.
     *
     * @return array<string, string|string[]> The keys and their kinds.
     */
    protected static function other_keys(): array {
        return [];
    }

    /**
     * Returns the keys allowed in this event's other data.
     *
     * @return string[] The allowed keys.
     */
    public static function allowed_other_keys(): array {
        return array_keys(static::other_keys());
    }

    /**
     * Validates the other data against the event's allowlist.
     *
     * @return void
     * @throws \coding_exception For a missing, unexpected or malformed key.
     */
    protected function validate_data() {
        parent::validate_data();

        $keys = static::other_keys();
        $other = $this->other ?? [];
        if (!$keys) {
            if (!empty($other)) {
                throw new \coding_exception('This event carries no other data.');
            }
            return;
        }
        if (!is_array($other)) {
            throw new \coding_exception('The other data must be an array.');
        }
        foreach (array_keys($other) as $key) {
            if (!array_key_exists($key, $keys)) {
                throw new \coding_exception("Unexpected key '{$key}' in the other data.");
            }
        }
        foreach ($keys as $key => $kind) {
            if (!array_key_exists($key, $other)) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
            $value = $other[$key];
            if ($kind === 'int') {
                $valid = is_int($value);
            } else if ($kind === 'bool') {
                $valid = is_bool($value);
            } else if ($kind === 'modname') {
                $valid = is_string($value) && $value !== '' && clean_param($value, PARAM_PLUGIN) === $value;
            } else {
                $valid = in_array($value, $kind, true);
            }
            if (!$valid) {
                throw new \coding_exception("The '{$key}' value in other is not valid.");
            }
        }
    }

    /**
     * Nothing in the other data needs mapping on restore.
     *
     * @return bool False.
     */
    public static function get_other_mapping() {
        return false;
    }
}
