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
 * A recording send_webhook task that gives up on a busy course lock at once.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\fixtures;

/**
 * A recording send_webhook task whose lock wait is zero, so a busy-lock test
 * does not wait the real timeout out.
 */
class quick_lock_send_webhook extends recording_send_webhook {
    /**
     * Seconds to wait for another task working on the same course.
     *
     * @return int The timeout.
     */
    protected function lock_timeout(): int {
        return 0;
    }
}
