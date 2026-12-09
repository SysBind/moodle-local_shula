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
 * Webhook tasks whose sends are recorded instead of made.
 *
 * Only send_payload() is replaced. Everything the tests then assert, which
 * course is read, what payload is built, whether a refusal is dropped or
 * re-thrown, runs through the real task code.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/records_sends.php');
require_once(__DIR__ . '/recording_send_webhook.php');
require_once(__DIR__ . '/recording_send_section_webhook.php');
require_once(__DIR__ . '/recording_bulk_sync.php');
require_once(__DIR__ . '/recording_send_structure_sync.php');
require_once(__DIR__ . '/quick_lock_send_webhook.php');
