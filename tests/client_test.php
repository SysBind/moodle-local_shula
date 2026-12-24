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
     * The status is what the tasks branch on: they drop a 4xx and re-throw the
     * rest, so a 3xx or a 5xx is retried and a 4xx is not.
     *
     * @param int $status The HTTP status the stub reports.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('undelivered_status_provider')]
    public function test_send_throws_webhook_failed_outside_2xx(int $status): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        $result = $this->send_through($this->stub_curl($status));

        $this->assertInstanceOf(\moodle_exception::class, $result);
        $this->assertSame('webhook_failed', $result->errorcode);
        $this->assertSame($status, (int)$result->a);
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
     * When no HTTP response arrives and cURL gives no error text, the
     * exception carries the fallback detail instead of an empty string.
     *
     * @return void
     */
    public function test_send_falls_back_to_no_error_detail_when_curl_error_is_blank(): void {
        $this->resetAfterTest();
        $this->configure_webhook();

        foreach (['', '   '] as $error) {
            $result = $this->send_through($this->stub_curl(0, 0, $error));

            $this->assertInstanceOf(\moodle_exception::class, $result);
            $this->assertSame('webhook_transport_failed', $result->errorcode);
            $this->assertSame('no error detail', $result->a);
        }
    }

    /**
     * With developer debugging off, send() traces a short dispatch line
     * instead of dumping the full pretty-printed payload.
     *
     * @return void
     */
    public function test_send_traces_short_dispatch_message_without_developer_debugging(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->configure_webhook();

        $previous = $CFG->debug;
        set_debugging(DEBUG_NONE);
        ob_start();
        try {
            $result = \local_shula\service\client::send(['event_type' => 'test'], $this->stub_curl(200));
            $output = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            set_debugging($previous);
        }

        $this->assertTrue($result);
        $this->assertStringContainsString("Shula Webhook: Dispatching 'test' event to Shula at ", $output);
        $this->assertStringNotContainsString('[SHULA]', $output);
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
     * @return \curl The stub.
     */
    private function stub_curl(
        int $status,
        int $errno = 0,
        string $error = '',
        bool $noinfo = false
    ): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        return new class ($status, $errno, $error, $noinfo) extends \curl {
            /** @var array The outcome post() reports. */
            private $outcome;

            /**
             * Stores the canned outcome.
             *
             * @param int    $status The http_code to report.
             * @param int    $errno  The cURL error number to report.
             * @param string $error  The error text to record.
             * @param bool   $noinfo Leave the info array empty.
             */
            public function __construct(int $status, int $errno, string $error, bool $noinfo) {
                parent::__construct();
                $this->outcome = [$status, $errno, $error, $noinfo];
            }

            /**
             * Reports the canned outcome instead of sending.
             *
             * @param string       $url     Ignored.
             * @param array|string $params  Ignored.
             * @param array        $options Ignored.
             * @return string The body core would return.
             */
            public function post($url, $params = '', $options = []) {
                [$status, $errno, $error, $noinfo] = $this->outcome;
                $this->info = $noinfo ? [] : ['http_code' => $status];
                $this->errno = $errno;
                $this->error = $error;
                return $error !== '' ? $error : '{}';
            }
        };
    }
}
