<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Core\IHttpRequest;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugPermissions;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use PHPUnit\Framework\TestCase;

/**
 * Failure paths of the permissions request made by PayplugPermissions when its 24 h cache is empty.
 */
class PayplugPermissionsFailure_test extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const SETTINGS = 'woocommerce_payplug_settings';
    private const TOKEN = 'sk_live_token';
    private const PERMISSIONS_KEY = 'payplug_permission_live';
    private const RETRY_KEY = 'payplug_permission_live_retry';
    private const ACCOUNT = '{"id":"acc_1","permissions":{"can_save_cards":true}}';

    /**
     * @var GatewayLogSpy logger returned by wc_get_logger()
     */
    private $log;

    /**
     * @var mixed
     */
    private $previous_handler;

    /**
     * @var int number of requests sent to the API
     */
    private $requests = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->delete_transients();
        update_option(self::SETTINGS, ['mode' => true, 'company_id' => 'acc_1']);
        $this->log = GatewayLogSpy::start()->capture_wc_logger();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        $this->requests = 0;
    }

    protected function tearDown(): void
    {
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        $this->log->stop();
        $this->delete_transients();
        delete_option(self::SETTINGS);
        parent::tearDown();
    }

    /**
     * @dataProvider temporary_failures
     */
    public function test_a_temporary_failure_keeps_the_settings_and_leaves_no_permission(array $reply): void
    {
        $this->api_answers($reply);

        $permissions = $this->permissions();

        self::assertSame([], $permissions->get_permissions());
        self::assertFalse($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertNotFalse(get_option(self::SETTINGS), 'The settings must not be deleted.');
        self::assertSame('error', $this->log->entries[0]['level']);
    }

    public function temporary_failures(): array
    {
        return [
            'API unreachable' => [['body' => false, 'status' => 0, 'errno' => 7, 'error' => 'Could not resolve host']],
            'server error' => [['body' => '{"object":"error"}', 'status' => 500]],
            'service unavailable' => [['body' => '<html>503</html>', 'status' => 503]],
            'reply that is not JSON' => [['body' => '<html>OK</html>', 'status' => 200]],
            'not found' => [['body' => '{"object":"error"}', 'status' => 404]],
        ];
    }

    public function test_the_log_gives_the_message_when_the_failure_has_no_error_object(): void
    {
        $this->api_answers(['body' => false, 'status' => 0, 'errno' => 7, 'error' => 'Could not resolve host']);

        $this->permissions();

        self::assertStringContainsString('Could not resolve host', $this->log->entries[0]['message']);
    }

    /**
     * @dataProvider refused_keys
     */
    public function test_a_refused_key_logs_the_merchant_out(int $status): void
    {
        $this->api_answers(['body' => '{"object":"error","message":"refused"}', 'status' => $status]);

        $permissions = $this->permissions();

        self::assertSame([], $permissions->get_permissions());
        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
        self::assertStringContainsString('refused', $this->log->entries[0]['message']);
    }

    public function refused_keys(): array
    {
        return ['unauthorized' => [401], 'forbidden' => [403]];
    }

    public function test_a_403_that_does_not_come_from_the_api_keeps_the_settings_and_delays_the_next_call(): void
    {
        $this->api_answers(['body' => '<html>Forbidden by proxy</html>', 'status' => 403]);

        $permissions = $this->permissions();

        self::assertSame([], $permissions->get_permissions());
        self::assertNotFalse(get_option(self::SETTINGS), 'A 403 without an API error body must not delete the settings.');
        self::assertNotFalse(get_transient(self::RETRY_KEY));
        self::assertSame('error', $this->log->entries[0]['level']);
    }

    public function test_the_failure_is_logged_even_when_the_gateway_logging_is_off(): void
    {
        $this->log->gateway_logging_off();
        $this->api_answers(['body' => false, 'status' => 0, 'errno' => 7, 'error' => 'Could not resolve host']);

        $this->permissions();

        self::assertCount(1, $this->log->entries);
        self::assertSame(['source' => 'payplug_gateway'], $this->log->entries[0]['context']);
    }

    /**
     * @dataProvider replies_without_permissions
     */
    public function test_a_reply_without_permissions_is_not_cached_and_delays_the_next_call(string $body): void
    {
        $this->api_answers(['body' => $body, 'status' => 200]);

        $first = $this->permissions();
        $second = $this->permissions();

        self::assertSame([], $first->get_permissions());
        self::assertSame([], $second->get_permissions());
        self::assertSame(1, $this->requests);
        self::assertNotFalse(get_transient(self::RETRY_KEY));
        self::assertFalse(get_transient(self::PERMISSIONS_KEY));
        self::assertNotFalse(get_option(self::SETTINGS));
    }

    public function replies_without_permissions(): array
    {
        return [
            'empty permissions' => ['{"id":"acc_1","permissions":[]}'],
        ];
    }

    public function test_the_delay_lasts_at_most_one_minute(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);

        $this->permissions();

        $timeout = (int) get_option('_transient_timeout_' . self::RETRY_KEY);
        self::assertGreaterThan(time(), $timeout);
        self::assertLessThanOrEqual(time() + MINUTE_IN_SECONDS, $timeout);
    }

    public function test_the_api_is_not_called_again_during_the_delay(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);
        $this->permissions();

        $second = $this->permissions();

        self::assertSame(1, $this->requests);
        self::assertSame([], $second->get_permissions());
    }

    public function test_the_api_is_called_again_once_the_delay_is_over(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);
        $this->permissions();
        delete_transient(self::RETRY_KEY);
        $this->api_answers(['body' => self::ACCOUNT, 'status' => 200]);

        $permissions = $this->permissions();

        self::assertTrue($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertSame(2, $this->requests);
    }

    public function test_a_new_token_is_not_delayed(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);
        $this->permissions();
        $this->api_answers(['body' => self::ACCOUNT, 'status' => 200]);

        $permissions = $this->permissions('sk_live_other_token');

        self::assertTrue($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertSame(2, $this->requests);
    }

    public function test_the_delay_does_not_store_the_token(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);

        $this->permissions();

        self::assertStringNotContainsString(self::TOKEN, (string) get_transient(self::RETRY_KEY));
    }

    public function test_the_delay_is_only_set_after_a_failure(): void
    {
        $this->api_answers(['body' => self::ACCOUNT, 'status' => 200]);

        $this->permissions();

        self::assertFalse(get_transient(self::RETRY_KEY));
        self::assertNotEmpty(get_transient(self::PERMISSIONS_KEY));
    }

    public function test_no_request_is_made_without_a_token(): void
    {
        $this->api_answers(['body' => self::ACCOUNT, 'status' => 200]);

        $permissions = $this->permissions('');

        self::assertSame(0, $this->requests);
        self::assertNotFalse(get_option(self::SETTINGS));
        self::assertFalse($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
    }

    public function test_clearing_the_permissions_ends_the_delay(): void
    {
        $this->api_answers(['body' => '{"object":"error"}', 'status' => 500]);
        $permissions = $this->permissions();

        $permissions->clear_permissions();

        self::assertFalse(get_transient(self::RETRY_KEY));
    }

    private function permissions(string $token = self::TOKEN): PayplugPermissions
    {
        $configuration = \Mockery::mock();
        $configuration->shouldReceive('get_option')->with('mode')->andReturn(true);
        $gateway = \Mockery::mock(PayplugGateway::class);
        $gateway->shouldReceive('get_configuration')->andReturn($configuration);

        return new PayplugPermissions($gateway, $token);
    }

    /**
     * Make the SDK answer every request with the same reply, and count the requests.
     *
     * @param array{body:mixed, status:int, errno?:int, error?:string} $reply
     */
    private function api_answers(array $reply): void
    {
        $test = $this;
        HttpClient::$REQUEST_HANDLER = new class ($reply, $test) implements IHttpRequest {
            private $reply;
            private $test;

            public function __construct(array $reply, $test)
            {
                $this->reply = $reply;
                $this->test = $test;
            }

            public function setopt($option, $value)
            {
                return true;
            }

            public function exec()
            {
                $this->test->count_request();

                return $this->reply['body'];
            }

            public function getinfo($option)
            {
                return $this->reply['status'];
            }

            public function close(): void
            {
            }

            public function error()
            {
                return $this->reply['error'] ?? '';
            }

            public function errno()
            {
                return $this->reply['errno'] ?? 0;
            }
        };
    }

    /**
     * @internal called by the fake request handler
     */
    public function count_request(): void
    {
        ++$this->requests;
    }

    private function delete_transients(): void
    {
        delete_transient(self::PERMISSIONS_KEY);
        delete_transient(self::RETRY_KEY);
    }
}
