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
 * A trait for webhook tasks whose sends are recorded instead of made.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\fixtures;

/**
 * Records every payload a task sends, and can refuse it as client::send() would.
 */
trait records_sends {
    /** @var array[] Every payload the task handed to send_payload(), in order. */
    public $sent = [];

    /** @var \moodle_exception|null What send_payload() throws after recording, if set. */
    public $refusal = null;

    /** @var bool What send_payload() reports: false is client::send() with no endpoint configured. */
    public $accepted = true;

    /** @var int The send, counted from 1, from which the refusal is thrown. */
    public $refusalfrom = 1;

    /** @var int How many times the task remembered its course as held by Shula. */
    public $remembered = 0;

    /**
     * Records the payload, then throws the configured refusal, if any.
     *
     * @param array $payload The webhook payload.
     * @return bool Whether Shula "accepted" the payload.
     * @throws \moodle_exception The configured refusal.
     */
    protected function send_payload(array $payload): bool {
        $this->sent[] = $payload;
        if ($this->refusal !== null && count($this->sent) >= $this->refusalfrom) {
            throw $this->refusal;
        }
        return $this->accepted;
    }

    /**
     * Counts the call, then remembers the course as the task would.
     *
     * @param int $courseid The course id.
     * @return void
     */
    protected function remember_live_course(int $courseid): void {
        $this->remembered++;
        parent::remember_live_course($courseid);
    }
}
