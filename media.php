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
 * Serves a course video to the student a signed link was made for.
 *
 * Shula signs the link for one student and one file. This script checks the
 * link, then acts as that student for this request and hands over to Moodle's
 * own file serving, so the activity's access rules, partial requests and
 * X-Sendfile apply as they do for pluginfile.php.
 *
 * The URL is this script, the file's pluginfile.php path, and the link's
 * values: u (user id), f (file id), h (content hash), e (expiry) and
 * s (signature).
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The link carries the user: no session is read or started.
define('NO_MOODLE_COOKIES', true);

// A video element is the reader: debugging output would corrupt the stream.
define('NO_DEBUG_DISPLAY', true);

// The signed link stands in for the login, as a user key does in tokenpluginfile.php.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use local_shula\local\media_link;
use local_shula\local\media_link_refused;

/**
 * Answers with a status and nothing else, and ends the request.
 *
 * @param int $status The HTTP status.
 * @return never
 */
function local_shula_media_refuse(int $status): never {
    header('Cache-Control: no-store');
    http_response_code($status);
    die();
}

try {
    $relativepath = (string)get_file_argument();
    $user = media_link::check(
        $relativepath,
        optional_param('u', '', PARAM_RAW),
        optional_param('f', '', PARAM_RAW),
        optional_param('h', '', PARAM_RAW),
        optional_param('e', '', PARAM_RAW),
        optional_param('s', '', PARAM_RAW)
    );
} catch (media_link_refused $refused) {
    local_shula_media_refuse($refused->getCode());
} catch (\moodle_exception $e) {
    // A value that is not a single string, for example.
    local_shula_media_refuse(403);
}

// Act as the student for this request, as require_user_key_login() does. Enrolments are
// read as they stand, without forcing their synchronisation: a player asks for a video in
// many requests.
\core\session\manager::write_close();
enrol_check_plugins($user, false);
\core\session\manager::set_user($user);
if (!defined('USER_KEY_LOGIN')) {
    define('USER_KEY_LOGIN', true);
}

try {
    media_link::require_activity_access($relativepath);
    file_pluginfile($relativepath, 0);
} catch (media_link_refused | \require_login_exception | \required_capability_exception $e) {
    local_shula_media_refuse(403);
} catch (\moodle_exception $e) {
    local_shula_media_refuse(404);
}
