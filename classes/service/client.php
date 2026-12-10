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
 * API client for the local_shula plugin.
 *
 * This class handles the low-level communication with the Shula AI tutor backend,
 * including HMAC signature generation and HTTP requests.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class client
 *
 * Sends JSON payloads to the configured Shula webhook endpoint.
 */
class client {
    /**
     * Sends a JSON payload to the Shula AI tutor backend.
     *
     * Generates an HMAC-SHA256 signature for the payload and sends it via POST
     * to an https endpoint, without following redirects.
     *
     * Only a 2xx response counts as delivered. Anything else throws, so the
     * calling adhoc task applies its response policy rather than completing
     * as though Shula had received the event: a refused or reset connection,
     * a timeout, a DNS failure, a host in curlsecurityblockedhosts, a redirect,
     * an error status.
     *
     * The task log gets the event type, the payload size and the status only:
     * never the payload, the endpoint or the response body.
     *
     * @param array      $payload The data to be sent.
     * @param \curl|null $curl    The cURL wrapper to send through. A seam for
     *                            tests; production callers pass nothing.
     * @return bool True when Shula accepted the payload, false when the plugin
     *              is not configured, or the endpoint is not https.
     * @throws \moodle_exception webhook_transport_failed when no HTTP response
     *                           arrived; webhook_failed_exception, carrying the
     *                           status, for any response outside 2xx.
     */
    public static function send($payload, ?\curl $curl = null) {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $secret = get_config('local_shula', 'shula_webhook_secret');
        $endpoint = trim((string)get_config('local_shula', 'shula_webhook_endpoint'));

        if (!$secret || $endpoint === '') {
            mtrace('Shula Webhook: Configuration missing. Aborting sync.');
            return false;
        }

        // The settings page refuses any other scheme; this covers a value
        // stored by other means.
        if (!\local_shula\admin\https_url_setting::is_https_url($endpoint)) {
            mtrace('Shula Webhook: the endpoint is not an https URL. Aborting sync.');
            return false;
        }

        $eventtype = (string)($payload['event_type'] ?? 'unknown');
        $payload['issuer'] = $CFG->wwwroot;
        $payload['sent_at'] = time();
        $jsonpayload = json_encode($payload);
        $signature = hash_hmac('sha256', $jsonpayload, $secret);

        mtrace("Shula Webhook: dispatching '{$eventtype}' (" . strlen($jsonpayload) . ' bytes).');

        // Moodle's curl wrapper applies the site's blocked hosts and ports.
        $curl = $curl ?? new \curl();

        $curl->setHeader('Content-Type: application/json');
        $curl->setHeader('X-Signature-Version: v1');
        $curl->setHeader('X-Moodle-Signature: ' . $signature);

        // Connection limits and certificate checks. Redirects are not
        // followed: a signed payload goes to the configured endpoint only.
        $options = [
            'CURLOPT_TIMEOUT'        => 60,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_FOLLOWLOCATION' => 0,
        ];

        $curl->post($endpoint, $jsonpayload, $options);

        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);

        // No status at all means no answer. errno alone would miss a blocked
        // host: core returns that as an error string with errno 0 and an
        // empty info array.
        if ($curl->get_errno() || $status === 0) {
            $detail = 'cURL error ' . (int)$curl->get_errno();
            mtrace("Shula Webhook: '{$eventtype}' got no HTTP response ({$detail}). The task will be retried.");
            throw new \moodle_exception('webhook_transport_failed', 'local_shula', '', $detail);
        }

        if ($status < 200 || $status >= 300) {
            mtrace("Shula Webhook: '{$eventtype}' answered with HTTP {$status}.");
            throw new webhook_failed_exception($status, self::retry_after($curl));
        }

        mtrace("Shula Webhook: '{$eventtype}' delivered (HTTP {$status}).");
        return true;
    }

    /**
     * Reads the delay a response's Retry-After header asks for.
     *
     * @param \curl $curl The cURL wrapper that received the response.
     * @return int|null The delay in seconds, or null when the header is
     *                  missing or unreadable.
     */
    public static function retry_after(\curl $curl): ?int {
        $headers = $curl->getResponse();
        if (!is_array($headers)) {
            return null;
        }
        foreach ($headers as $name => $value) {
            if (strcasecmp(trim((string)$name), 'Retry-After') !== 0) {
                continue;
            }
            $value = trim(is_array($value) ? (string)end($value) : (string)$value);
            if ($value === '') {
                return null;
            }
            if (ctype_digit($value)) {
                return (int)$value;
            }
            // An HTTP date.
            $time = strtotime($value);
            if ($time === false) {
                return null;
            }
            return max(0, $time - \core\di::get(\core\clock::class)->time());
        }
        return null;
    }
}
