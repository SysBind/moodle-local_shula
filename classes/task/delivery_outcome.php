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
 * The outcomes of delivering one payload.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

/**
 * What the delivery trait's deliver() reports.
 *
 * A class rather than constants on the trait: a trait may only declare
 * constants from PHP 8.2, and Moodle 4.5 supports PHP 8.1.
 */
final class delivery_outcome {
    /** Shula accepted the payload. */
    public const DELIVERED = 1;

    /** The plugin is not configured to send; nothing was contacted. */
    public const UNSENT = 2;

    /** Shula refused the payload for good; the task is dropped. */
    public const DROPPED = 3;

    /** Shula asked for a later retry; the task is deferred. */
    public const DEFERRED = 4;
}
