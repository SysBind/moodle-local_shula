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
 * The exception for a webhook response outside 2xx.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Thrown by client::send() for a response outside 2xx.
 *
 * Its error code and $a are those of the plain webhook_failed exception the
 * client threw before, the status, so existing handling still matches. It
 * also carries the delay a 408 or 429 response asked for.
 */
class webhook_failed_exception extends \moodle_exception {
    /** @var int The HTTP status. */
    public int $status;

    /** @var int|null The seconds the response's Retry-After asked for, if any. */
    public ?int $retryafter;

    /**
     * Creates the exception.
     *
     * @param int      $status     The HTTP status.
     * @param int|null $retryafter The Retry-After delay in seconds, if any.
     */
    public function __construct(int $status, ?int $retryafter = null) {
        $this->status = $status;
        $this->retryafter = $retryafter;
        parent::__construct('webhook_failed', 'local_shula', '', $status);
    }
}
