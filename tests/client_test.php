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
 * PHPUnit tests for the Shula API client.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;

/**
 * Tests for the Shula API client.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\client::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class client_test extends advanced_testcase {
    /**
     * Without a secret nothing is sent.
     *
     * @return void
     */
    public function test_send_aborts_without_secret(): void {
        $this->resetAfterTest();
        set_config('shula_webhook_secret', '', 'local_shula');

        // The client traces to cron output, which PHPUnit flags as unexpected.
        ob_start();
        $result = \local_shula\service\client::send(['event_type' => 'test']);
        ob_end_clean();
        $this->assertFalse($result);
    }

    /**
     * Without an endpoint nothing is sent, even through a transport that
     * would report success: the client stops before any request.
     *
     * @return void
     */
    public function test_send_aborts_without_endpoint(): void {
        $this->resetAfterTest();
        $this->configure_webhook();
        set_config('shula_webhook_endpoint', '', 'local_shula');

        $this->assertFalse($this->send_through($this->stub_curl(200)));
    }

    /**
     * A 2xx is the only response that counts as delivered.
     *
     * @param int $status The HTTP status the stub reports.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('delivered_status_provider')]
    public function test_send_returns_true_only_for_a_2xx(int $status): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        $this->assertTrue($this->send_through($this->stub_curl($status)));
    }

    /**
     * Statuses send() must treat as delivered.
     *
     * @return array Status code by case name.
     */
    public static function delivered_status_provider(): array {
        return [
            'ok' => [200],
            'no content' => [204],
        ];
    }

    /**
     * Any status outside 2xx throws webhook_failed, carrying the status.
     *
     * The status is what the tasks branch on: they defer a 408 or a 429, drop
     * any other 3xx or 4xx, and re-throw the rest, so only a 5xx is retried
     * through the task's failure backoff.
     *
     * @param int $status The HTTP status the stub reports.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('undelivered_status_provider')]
    public function test_send_throws_webhook_failed_outside_2xx(int $status): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        $result = $this->send_through($this->stub_curl($status));

        $this->assertInstanceOf(\local_shula\service\webhook_failed_exception::class, $result);
        $this->assertSame('webhook_failed', $result->errorcode);
        $this->assertSame($status, (int)$result->a);
        $this->assertSame($status, $result->status);
    }

    /**
     * Statuses send() must not treat as delivered.
     *
     * @return array Status code by case name.
     */
    public static function undelivered_status_provider(): array {
        return [
            'redirect' => [302],
            'bad request' => [400],
            'unavailable' => [503],
        ];
    }

    /**
     * A request that got no HTTP response at all throws, so it is retried.
     *
     * This used to read as success: an http_code of 0 is not >= 400, so the
     * task completed and the webhook was lost while Shula was unreachable.
     *
     * @return void
     */
    public function test_send_throws_when_no_response_arrives(): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        $result = $this->send_through(
            $this->stub_curl(0, CURLE_RECV_ERROR, 'Recv failure: Connection reset by peer')
        );

        $this->assertInstanceOf(\moodle_exception::class, $result);
        $this->assertSame('webhook_transport_failed', $result->errorcode);
    }

    /**
     * A host in curlsecurityblockedhosts throws as well.
     *
     * Core reports a blocked URL with errno 0 and an empty info array, so a
     * check on errno alone would still call it delivered.
     *
     * @return void
     */
    public function test_send_throws_for_a_blocked_host(): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        $result = $this->send_through($this->stub_curl(0, 0, 'The URL is blocked.', true));

        $this->assertInstanceOf(\moodle_exception::class, $result);
        $this->assertSame('webhook_transport_failed', $result->errorcode);
    }

    /**
     * An endpoint stored without https, by any means, is never contacted.
     *
     * @param string $endpoint The stored endpoint.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('insecure_endpoint_provider')]
    public function test_send_refuses_an_endpoint_without_https(string $endpoint): void {
        $this->resetAfterTest();
        $this->configure_webhook();
        set_config('shula_webhook_endpoint', $endpoint, 'local_shula');
        $curl = $this->stub_curl(200);

        $this->assertFalse($this->send_through($curl));
        $this->assertNull($curl->posted);
    }

    /**
     * Endpoints the client must not post to.
     *
     * @return array Endpoint by case name.
     */
    public static function insecure_endpoint_provider(): array {
        return [
            'plain http'  => ['http://shula.invalid/api/v1/webhook/moodle/'],
            'no scheme'   => ['shula.invalid/api/v1/webhook/moodle/'],
            'other scheme' => ['ftp://shula.invalid/'],
            'no host'     => ['https:///api/v1/webhook/moodle/'],
            'user'        => ['https://user@shula.invalid/x'],
            'user and password' => ['https://user:pass@shula.invalid/x'],
        ];
    }

    /**
     * The request goes to the configured endpoint, verifies the certificate,
     * and does not follow redirects.
     *
     * @return void
     */
    public function test_send_does_not_follow_redirects(): void {
        $this->resetAfterTest();
        $this->configure_webhook();
        $curl = $this->stub_curl(200);

        $this->assertTrue($this->send_through($curl));

        [$url, , $options] = $curl->posted;
        $this->assertSame('https://shula.invalid/api/v1/webhook/moodle/', $url);
        $this->assertSame(0, $options['CURLOPT_FOLLOWLOCATION']);
        $this->assertTrue($options['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(2, $options['CURLOPT_SSL_VERIFYHOST']);
    }

    /**
     * A refused response carries the delay its Retry-After header asks for.
     *
     * @param array    $headers  The response headers.
     * @param int|null $expected The delay the exception should carry.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('retry_after_provider')]
    public function test_a_refusal_carries_its_retry_after(array $headers, ?int $expected): void {
        $this->resetAfterTest();
        $this->configure_webhook();
        $this->mock_clock_with_frozen(1793664000);

        $result = $this->send_through($this->stub_curl(429, 0, '', false, $headers));

        $this->assertInstanceOf(\local_shula\service\webhook_failed_exception::class, $result);
        $this->assertSame($expected, $result->retryafter);
    }

    /**
     * Retry-After forms, and the delay each one means.
     *
     * @return array Headers and expected delay by case name.
     */
    public static function retry_after_provider(): array {
        return [
            'seconds'       => [['Retry-After' => '120'], 120],
            'header case'   => [['retry-after' => ' 30 '], 30],
            'http date'     => [['Retry-After' => gmdate('D, d M Y H:i:s', 1793664000 + 600) . ' GMT'], 600],
            'date passed'   => [['Retry-After' => gmdate('D, d M Y H:i:s', 1793664000 - 600) . ' GMT'], 0],
            'unreadable'    => [['Retry-After' => 'soon'], null],
            'empty'         => [['Retry-After' => ''], null],
            'missing'       => [['Content-Type' => 'application/json'], null],
            'repeated'      => [['Retry-After' => ['10', '45']], 45],
        ];
    }

    /**
     * A response core recorded no header array for carries no delay.
     *
     * @param mixed $response What curl::getResponse() returns.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('no_header_array_provider')]
    public function test_a_response_without_a_header_array_has_no_retry_after($response): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $curl->response = $response;

        $this->assertNull(\local_shula\service\client::retry_after($curl));
    }

    /**
     * Header records that are not arrays.
     *
     * @return array The recorded response by case name.
     */
    public static function no_header_array_provider(): array {
        return [
            'null'   => [null],
            'string' => ['Retry-After: 120'],
        ];
    }

    /**
     * The trace names the event type, the size and the status, and never the
     * endpoint, the payload or the response body.
     *
     * @return void
     */
    public function test_the_trace_leaves_out_the_endpoint_payload_and_body(): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        ob_start();
        try {
            \local_shula\service\client::send(
                ['event_type' => 'file_updated', 'content' => 'private-course-text'],
                $this->stub_curl(500, 0, '', false, [], 'private-response-body')
            );
            $this->fail('A 500 must throw.');
        } catch (\local_shula\service\webhook_failed_exception $e) {
            $this->assertSame(500, $e->status);
        } finally {
            $trace = ob_get_clean();
        }

        $this->assertStringContainsString("'file_updated'", $trace);
        $this->assertStringContainsString('HTTP 500', $trace);
        $this->assertStringNotContainsString('shula.invalid', $trace);
        $this->assertStringNotContainsString('private-course-text', $trace);
        $this->assertStringNotContainsString('private-response-body', $trace);
        $this->assertStringNotContainsString('test_secret', $trace);
    }

    /**
     * Stores a webhook secret and an endpoint the stub never contacts.
     *
     * @return void
     */
    private function configure_webhook(): void {
        set_config('shula_webhook_secret', 'test_secret', 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
    }

    /**
     * Calls send() through a stub with its trace output buffered.
     *
     * send() traces every dispatch, and this suite is strict about output.
     *
     * @param \curl $curl The stub to send through.
     * @return bool|\moodle_exception What send() returned, or what it threw.
     */
    private function send_through(\curl $curl) {
        ob_start();
        try {
            return \local_shula\service\client::send(['event_type' => 'test'], $curl);
        } catch (\moodle_exception $e) {
            return $e;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Builds a cURL wrapper whose post() reports a canned outcome.
     *
     * Subclasses core's \curl, so send() accepts it, and overrides post()
     * alone: no request leaves the test.
     *
     * @param int    $status The http_code to report; 0 for none.
     * @param int    $errno  The cURL error number to report.
     * @param string $error  The error text core would record.
     * @param bool   $noinfo Leave the info array empty, as core does for a
     *                       blocked host.
     * @param array  $headers The response headers to report.
     * @param string $body    The response body to return.
     * @return \curl The stub, which records what was posted in $posted.
     */
    private function stub_curl(
        int $status,
        int $errno = 0,
        string $error = '',
        bool $noinfo = false,
        array $headers = [],
        string $body = '{}'
    ): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        return new class ($status, $errno, $error, $noinfo, $headers, $body) extends \curl {
            /** @var array The outcome post() reports. */
            private $outcome;

            /** @var array|null The URL, body and options of the post, if one was made. */
            public $posted = null;

            /**
             * Stores the canned outcome.
             *
             * @param int    $status The http_code to report.
             * @param int    $errno  The cURL error number to report.
             * @param string $error  The error text to record.
             * @param bool   $noinfo Leave the info array empty.
             * @param array  $headers The response headers to report.
             * @param string $body    The response body to return.
             */
            public function __construct(
                int $status,
                int $errno,
                string $error,
                bool $noinfo,
                array $headers,
                string $body
            ) {
                parent::__construct();
                $this->outcome = [$status, $errno, $error, $noinfo, $headers, $body];
            }

            /**
             * Reports the canned outcome instead of sending.
             *
             * @param string       $url     The URL, recorded.
             * @param array|string $params  The body, recorded.
             * @param array        $options The options, recorded.
             * @return string The body core would return.
             */
            public function post($url, $params = '', $options = []) {
                [$status, $errno, $error, $noinfo, $headers, $body] = $this->outcome;
                $this->posted = [$url, $params, $options];
                $this->info = $noinfo ? [] : ['http_code' => $status];
                $this->errno = $errno;
                $this->error = $error;
                $this->response = $headers;
                return $error !== '' ? $error : $body;
            }
        };
    }
}
