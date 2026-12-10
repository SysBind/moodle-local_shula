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
 * Signed media links for the local_shula plugin.
 *
 * Shula holds none of a course's video. To play a lecture in the tutor, it
 * gives the student a link to media.php on this site, signed with the secret
 * the two already share. The link names one student and one file, and expires.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\local;

use local_shula\service\payload_builder;

/**
 * Class media_link
 *
 * Checks a signed media link. Passing the checks is not permission to see the
 * file: media.php then acts as the student and lets Moodle decide.
 */
class media_link {
    /** @var string The first line of the signed string: what is signed, and the version of its layout. */
    public const CANONICAL_PREFIX = 'shula-media-v1';

    /**
     * Builds the string a link's signature covers.
     *
     * It signs the values, never the URL, so how a browser or a proxy encodes
     * a file name cannot change it.
     *
     * @param string $userid       The id of the Moodle user the link is for.
     * @param string $fileid       The id of the file's row in the files table.
     * @param string $contenthash  The file's content hash.
     * @param string $expires      When the link expires, in Unix seconds.
     * @param string $relativepath The file's path as pluginfile.php takes it, decoded, with its leading slash.
     * @return string The lines to sign, joined with newlines.
     */
    public static function canonical_string(
        string $userid,
        string $fileid,
        string $contenthash,
        string $expires,
        string $relativepath
    ): string {
        return implode("\n", [self::CANONICAL_PREFIX, $userid, $fileid, $contenthash, $expires, $relativepath]);
    }

    /**
     * Signs a link's values.
     *
     * @param string $secret       The secret shared with Shula.
     * @param string $userid       The id of the Moodle user the link is for.
     * @param string $fileid       The id of the file's row in the files table.
     * @param string $contenthash  The file's content hash.
     * @param string $expires      When the link expires, in Unix seconds.
     * @param string $relativepath The file's path as pluginfile.php takes it, decoded, with its leading slash.
     * @return string The HMAC-SHA256 of the signed string, in lowercase hex.
     */
    public static function sign(
        string $secret,
        string $userid,
        string $fileid,
        string $contenthash,
        string $expires,
        string $relativepath
    ): string {
        return hash_hmac(
            'sha256',
            self::canonical_string($userid, $fileid, $contenthash, $expires, $relativepath),
            $secret
        );
    }

    /**
     * Checks a link and returns the user it was signed for.
     *
     * The link must carry a valid signature and be unexpired. Its path must
     * name a video in a teacher file area, and that file must still be the
     * one signed: the same row with the same content. A file deleted and
     * uploaded again has a new row; one overwritten in the file picker keeps
     * its row and changes its content. The user must be able to log in.
     *
     * @param string   $relativepath The file's path as pluginfile.php takes it.
     * @param string   $userid       The link's user id.
     * @param string   $fileid       The link's file id.
     * @param string   $contenthash  The link's content hash.
     * @param string   $expires      The link's expiry, in Unix seconds.
     * @param string   $signature    The link's signature.
     * @param int|null $now          The current time. A seam for tests; production callers pass nothing.
     * @return \stdClass The user record.
     * @throws media_link_refused With status 403 for a link that is not valid for anyone,
     *                            and 404 for one whose file is not there to serve.
     */
    public static function check(
        string $relativepath,
        string $userid,
        string $fileid,
        string $contenthash,
        string $expires,
        string $signature,
        ?int $now = null
    ): \stdClass {
        global $DB;

        $secret = (string)get_config('local_shula', 'shula_webhook_secret');
        if ($secret === '' || $relativepath === '') {
            throw new media_link_refused(403);
        }

        $expected = self::sign($secret, $userid, $fileid, $contenthash, $expires, $relativepath);
        if (!hash_equals($expected, $signature)) {
            throw new media_link_refused(403);
        }
        if (!ctype_digit($userid) || !ctype_digit($fileid) || !ctype_digit($expires)) {
            throw new media_link_refused(403);
        }
        if ((int)$expires < ($now ?? time())) {
            throw new media_link_refused(403);
        }

        $file = self::locate_file($relativepath);
        if (
            !$file
            || (string)$file->get_id() !== $fileid
            || !hash_equals($file->get_contenthash(), $contenthash)
            || strpos((string)$file->get_mimetype(), 'video/') !== 0
        ) {
            throw new media_link_refused(404);
        }

        $user = $DB->get_record('user', ['id' => (int)$userid]);
        if (!$user) {
            throw new media_link_refused(403);
        }
        try {
            // As a login with a user key does: no deleted, suspended, unconfirmed or guest account, and none set to "no login".
            \core_user::require_active_user($user, true, true);
        } catch (\moodle_exception $e) {
            throw new media_link_refused(403);
        }

        return $user;
    }

    /**
     * Checks that the current user may open the activity a path's file belongs to.
     *
     * Core's file serving makes the same check, but answers a refusal with a
     * redirect to the enrolment or login page unless the request asks for a
     * byte range. Made here first, a refusal is the same empty answer for
     * every request, and names no course.
     *
     * @param string $relativepath The file's path as pluginfile.php takes it, already accepted by check().
     * @return void
     * @throws media_link_refused With status 403 when the user may not open the activity.
     */
    public static function require_activity_access(string $relativepath): void {
        $contextid = (int)explode('/', ltrim($relativepath, '/'))[0];
        try {
            [, $course, $cm] = get_context_info_array($contextid);
            require_login($course, false, $cm, false, true);
        } catch (\moodle_exception $e) {
            throw new media_link_refused(403);
        }
    }

    /**
     * Finds the file a pluginfile.php path names, in the teacher file areas only.
     *
     * The path is the context id, the component, the file area, the item id,
     * any folders, then the file name. An intro area's path has no item id:
     * its files are always item 0, and core leaves the segment out.
     *
     * @param string $relativepath The path, with its leading slash.
     * @return \stored_file|null The file, or null when the path is malformed, is outside the
     *                           teacher file areas, or names no file.
     */
    public static function locate_file(string $relativepath): ?\stored_file {
        $segments = explode('/', ltrim($relativepath, '/'));
        if (count($segments) < 4) {
            return null;
        }

        $contextid = array_shift($segments);
        $component = array_shift($segments);
        $filearea = array_shift($segments);
        $teacherareas = payload_builder::get_safe_teacher_fileareas();
        if (!ctype_digit($contextid) || !in_array($filearea, $teacherareas[$component] ?? [], true)) {
            return null;
        }

        $itemid = '0';
        if ($filearea !== 'intro') {
            $itemid = array_shift($segments);
            if (!ctype_digit($itemid) || !$segments) {
                return null;
            }
        }

        $filename = array_pop($segments);
        $filepath = $segments ? '/' . implode('/', $segments) . '/' : '/';
        if ($filename === '' || $filename === '.') {
            return null;
        }

        $file = get_file_storage()->get_file((int)$contextid, $component, $filearea, (int)$itemid, $filepath, $filename);
        return $file ?: null;
    }
}
