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
 * A stand-in for the Shula backend, for Behat runs only.
 *
 * It implements the part of the backend contract the Phase 5 scenarios need:
 * it records the course state messages the plugin sends (signed with the
 * webhook secret), and answers an LTI launch into a course whose last
 * recorded state is disabled with the "course blocked" message.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.RequireLogin.Missing -- Shula's backend has no Moodle session.
require_once(__DIR__ . '/../../../../../config.php');

defined('BEHAT_SITE_RUNNING') || die();

require_once(__DIR__ . '/backend_stub_store.php');

$store = new \local_shula\tests\behat\backend_stub_store();
$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_MOODLE_SIGNATURE'] ?? '';

if ($signature !== '') {
    // A webhook.
    $expected = hash_hmac('sha256', $body, (string)get_config('local_shula', 'shula_webhook_secret'));
    if (!hash_equals($expected, $signature)) {
        http_response_code(401);
        echo 'Bad signature.';
        exit;
    }
    $payload = json_decode($body, true);
    if (!is_array($payload) || empty($payload['event_type'])) {
        http_response_code(400);
        echo 'Bad payload.';
        exit;
    }
    $store->record($payload);
    echo 'OK';
    exit;
}

// An LTI launch.
$courseid = optional_param('context_id', 0, PARAM_INT);
$issuer = (string)$CFG->wwwroot;
$institutionid = (string)get_config('local_shula', 'shula_institution_id');
$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/shula/tests/behat/fixtures/backend_stub.php');
echo html_writer::start_tag('html') . html_writer::start_tag('body');
if ($store->state($courseid, $issuer, $institutionid) === 'disabled') {
    echo html_writer::tag('p', 'Shula AI is turned off for this course. Please contact your administrator.');
} else {
    echo html_writer::tag('p', 'Shula AI is ready for course ' . $courseid . '.');
    $activities = $store->available_activities($courseid, $issuer, $institutionid);
    if ($activities) {
        $items = '';
        foreach ($activities as $name) {
            $items .= html_writer::tag('li', s($name));
        }
        echo html_writer::tag('ul', $items);
    }
}
echo html_writer::end_tag('body') . html_writer::end_tag('html');
