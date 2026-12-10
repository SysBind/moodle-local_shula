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
 * Admin setting for the webhook endpoint.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\admin;

/**
 * A text setting that saves an https URL with a host, or nothing.
 *
 * Course content is signed but not encrypted by the plugin, so it is only
 * ever sent over TLS. client::send() applies the same rule to a value stored
 * by other means.
 */
class https_url_setting extends \admin_setting_configtext {
    /**
     * Creates the setting.
     *
     * @param string $name           The setting's name, plugin/name.
     * @param string $visiblename    The localised label.
     * @param string $description    The localised description.
     * @param string $defaultsetting The default value.
     */
    public function __construct($name, $visiblename, $description, $defaultsetting) {
        parent::__construct($name, $visiblename, $description, $defaultsetting, PARAM_URL);
        // A URL reads left to right in every language.
        $this->set_force_ltr(true);
    }

    /**
     * Accepts an empty value, or an https URL with a host.
     *
     * @param string $data The submitted value.
     * @return true|string True when the value can be saved, otherwise the error.
     */
    public function validate($data) {
        $data = trim((string)$data);
        if ($data === '') {
            return true;
        }
        if (clean_param($data, PARAM_URL) !== $data || !self::is_https_url($data)) {
            return get_string('webhook_endpoint_https', 'local_shula');
        }
        return true;
    }

    /**
     * Reports whether a URL uses https, names a host, and carries no user
     * name or password.
     *
     * @param string $url The URL.
     * @return bool True for an https URL with a host and no user part.
     */
    public static function is_https_url(string $url): bool {
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }
}
