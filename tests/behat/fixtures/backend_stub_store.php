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
 * What the Behat backend stub has received.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\behat;

/**
 * Class backend_stub_store
 *
 * Kept in a JSON file in the Behat site's dataroot, which every Behat run
 * resets.
 */
class backend_stub_store {
    /**
     * Returns the file.
     *
     * @return string The path.
     */
    private function file(): string {
        global $CFG;
        return $CFG->dataroot . '/local_shula_backend_stub.json';
    }

    /**
     * Returns every payload received, oldest first.
     *
     * @return array[] The payloads.
     */
    public function all(): array {
        $file = $this->file();
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        return is_array($data) ? $data : [];
    }

    /**
     * Records a payload.
     *
     * @param array $payload The payload.
     * @return void
     */
    public function record(array $payload): void {
        $all = $this->all();
        $all[] = $payload;
        file_put_contents($this->file(), json_encode($all), LOCK_EX);
    }

    /**
     * Forgets everything.
     *
     * @return void
     */
    public function reset(): void {
        @unlink($this->file());
    }

    /**
     * Returns a course's last recorded state, as the backend would hold it.
     *
     * @param int $courseid The course id.
     * @return string|null 'enabled', 'disabled', or null when nothing was recorded.
     */
    public function state(int $courseid): ?string {
        $state = null;
        foreach ($this->all() as $payload) {
            if ((int)($payload['course']['moodle_course_id'] ?? 0) !== $courseid) {
                continue;
            }
            if ($payload['event_type'] === 'course_disabled') {
                $state = 'disabled';
            } else if ($payload['event_type'] === 'course_enabled') {
                $state = 'enabled';
            }
        }
        return $state;
    }
}
