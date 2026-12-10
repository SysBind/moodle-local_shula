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
 * The refusal of a signed media link.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\local;

/**
 * Class media_link_refused
 *
 * Thrown when a signed media link fails a check. Its code is the HTTP status
 * to answer with, 403 or 404. It carries no message: the answer names no
 * reason.
 */
class media_link_refused extends \Exception {
    /**
     * Builds the refusal.
     *
     * @param int $status The HTTP status to answer with.
     */
    public function __construct(int $status) {
        parent::__construct('', $status);
    }
}
