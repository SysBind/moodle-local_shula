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
 * Detection of courses that host the Shula LTI tool.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Answers whether a course hosts the Shula LTI tool, which is what makes the
 * observer report its changes to Shula.
 *
 * A course hosts the tool when one of its External tool activities uses a
 * tool whose URL is on the configured host. The host is compared exactly and
 * in any case, the port only when the setting gives one. The URLs read are the
 * tool type's base URL, for a site tool or a course's own copy, and the
 * activity's own launch URLs, which activities configured by hand before
 * Moodle 4.3 carry. The type's other configuration values are not read.
 */
class shula_lti {
    /**
     * Reports whether one course hosts the configured Shula LTI tool.
     *
     * One External tool can be left out of the answer, which then says
     * whether the course hosts the tool apart from that activity. That tells
     * the tool that makes a course a Shula course from one added to a course
     * that already is.
     *
     * @param int      $courseid         The Moodle course id.
     * @param string   $setting          The configured tool host, as parse_tool_host() reads it.
     * @param int|null $exceptinstanceid The id, in the lti table, of an External tool
     *                                   to leave out; null to leave none out.
     * @return bool True when the tool is present; false also when the setting is
     *              empty or not a host.
     */
    public static function course_uses_shula_lti(int $courseid, string $setting, ?int $exceptinstanceid = null): bool {
        global $DB;

        $toolhost = self::parse_tool_host($setting);
        if ($toolhost === null) {
            return false;
        }

        // An activity whose tool type was deleted keeps the dangling typeid,
        // hence the LEFT JOIN: its own URLs are all that is left to match.
        $sql = "SELECT l.id, l.toolurl, l.securetoolurl, t.baseurl
                  FROM {lti} l
             LEFT JOIN {lti_types} t ON t.id = l.typeid
                 WHERE l.course = :courseid";
        $params = ['courseid' => $courseid];
        if ($exceptinstanceid !== null) {
            $sql .= " AND l.id <> :exceptinstanceid";
            $params['exceptinstanceid'] = $exceptinstanceid;
        }
        foreach ($DB->get_records_sql($sql, $params) as $activity) {
            foreach ([$activity->baseurl, $activity->toolurl, $activity->securetoolurl] as $url) {
                if (self::url_is_on_host((string)$url, $toolhost)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Reads a tool host setting: a host, with its port when the tool's URL has one.
     *
     * The host is what PARAM_HOST accepts, a domain name or an IPv4 address;
     * the port is 1 to 65535. The settings page saves only a value this
     * accepts, so a value it refuses was stored some other way, and matches
     * nothing.
     *
     * @param string $value The setting, such as tool.example.com or localhost:8000.
     * @return array|null The lowercased host under 'host' and the port or null
     *                    under 'port'; null when the value is empty or not a host.
     */
    public static function parse_tool_host(string $value): ?array {
        if (!preg_match('/^([^:]+)(?::(\d{1,5}))?$/', $value, $matches)) {
            return null;
        }

        $host = $matches[1];
        if (!\core\ip_utils::is_domain_name($host) && !\core\ip_utils::is_ipv4_address($host)) {
            return null;
        }

        $port = null;
        if (isset($matches[2])) {
            $port = (int)$matches[2];
            if ($port < 1 || $port > 65535) {
                return null;
            }
        }

        return ['host' => self::normalise_host($host), 'port' => $port];
    }

    /**
     * Reports whether a URL is on the tool host.
     *
     * @param string $url      A tool URL as stored, possibly empty.
     * @param array  $toolhost The setting, as parse_tool_host() returns it.
     * @return bool True when the URL's host, and its port if the setting has
     *              one, are the tool host's.
     */
    private static function url_is_on_host(string $url, array $toolhost): bool {
        // As mod_lti reads a tool URL (lti_get_url_thumbprint()): without a
        // scheme, parse_url() would put the host in the path.
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }

        // An empty URL becomes "http://", which parse_url() refuses.
        $parts = parse_url($url);
        if (empty($parts['host'])) {
            return false;
        }
        if (self::normalise_host($parts['host']) !== $toolhost['host']) {
            return false;
        }
        if ($toolhost['port'] === null) {
            return true;
        }

        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        return $port === $toolhost['port'];
    }

    /**
     * Puts a host in the form hosts are compared in.
     *
     * @param string $host A host from the setting or from a URL.
     * @return string The host in lower case, without a fully qualified name's
     *                trailing dot.
     */
    private static function normalise_host(string $host): string {
        return strtolower(rtrim($host, '.'));
    }
}
