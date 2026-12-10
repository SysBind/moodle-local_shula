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
     * Generates an HMAC-SHA256 signature for the payload and sends it via POST.
     *
     * Only a 2xx response counts as delivered. Anything else throws, so the
     * calling adhoc task fails and Moodle retries it, rather than completing
     * as though Shula had received the event: a refused or reset connection,
     * a timeout, a DNS failure, a host in curlsecurityblockedhosts, a redirect,
     * an error status. The callers' own handling still drops a 4xx, which is a
     * payload Shula will never accept.
     *
     * @param array      $payload The data to be sent.
     * @param \curl|null $curl    The cURL wrapper to send through. A seam for
     *                            tests; production callers pass nothing.
     * @return bool True when Shula accepted the payload, false when the plugin
     *              is not configured.
     * @throws \moodle_exception webhook_transport_failed when no HTTP response
     *                           arrived; webhook_failed, carrying the status,
     *                           for any response outside 2xx.
     */
    public static function send($payload, ?\curl $curl = null) {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $secret = get_config('local_shula', 'shula_webhook_secret');
        $endpoint = get_config('local_shula', 'shula_webhook_endpoint');

        if (!$secret || !$endpoint) {
            mtrace('Shula Webhook: Configuration missing. Aborting sync.');
            return false;
        }

        $payload['issuer'] = $CFG->wwwroot;
        $payload['sent_at'] = time();
        $jsonpayload = json_encode($payload);
        $signature = hash_hmac('sha256', $jsonpayload, $secret);

        // With developer debugging on, the whole payload goes to the task log.
        if (debugging('', DEBUG_DEVELOPER)) {
            $prettypayload = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            mtrace("\n=======================================================");
            mtrace("[SHULA] [" . date('Y-m-d H:i:s') . "] DISPATCH: {$payload['event_type']}");
            mtrace("=======================================================");
            mtrace($prettypayload);
            mtrace("=======================================================\n");
        } else {
            mtrace("Shula Webhook: Dispatching '{$payload['event_type']}' event to Shula at {$endpoint}...");
        }

        // Moodle's curl wrapper applies the site's blocked hosts and ports.
        $curl = $curl ?? new \curl();

        $curl->setHeader('Content-Type: application/json');
        $curl->setHeader('X-Signature-Version: v1');
        $curl->setHeader('X-Moodle-Signature: ' . $signature);

        // Connection limits and certificate checks.
        $options = [
            'CURLOPT_TIMEOUT'        => 60,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
        ];

        $response = $curl->post($endpoint, $jsonpayload, $options);

        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);

        // No status at all means no answer. errno alone would miss a blocked
        // host: core returns that as an error string with errno 0 and an
        // empty info array.
        if ($curl->get_errno() || $status === 0) {
            $error = trim((string)$curl->error);
            $detail = $error !== '' ? $error : 'no error detail';
            mtrace("Shula Webhook: no HTTP response ({$detail}). The task will be retried.");
            throw new \moodle_exception('webhook_transport_failed', 'local_shula', '', $detail);
        }

        if ($status < 200 || $status >= 300) {
            mtrace("Shula Webhook Error[HTTP {$status}]: " . $response);
            throw new \moodle_exception('webhook_failed', 'local_shula', '', $status);
        }

        return true;
    }
}
