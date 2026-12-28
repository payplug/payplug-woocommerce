<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Core\IHttpRequest;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\WooCommerceAjaxFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Failure paths of the account request made by PayplugWoocommerceHelper when the account cache is empty.
 */
class PayplugWoocommerceHelperAccountFailure_test extends TestCase
{
    use MockeryPHPUnitIntegration;
    use WooCommerceAjaxFixtures;

    private const SETTINGS = 'woocommerce_payplug_settings';
    private const TOKEN = 'sk_live_token';
    private const ACCOUNT_KEY = 'payplug_config_live';
    private const RETRY_KEY = 'payplug_config_live_retry';
    private const ACCOUNT = ['body' => '{"id":"acc_1","country":"FR","permissions":{"can_use_oney":true}}', 'status' => 200];
    private const UNREACHABLE = ['body' => false, 'status' => 0, 'errno' => 6, 'error' => 'Could not resolve host'];
    private const SERVER_ERROR = ['body' => '{"object":"error"}', 'status' => 500];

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
        $this->connect(self::TOKEN);
        $this->log = GatewayLogSpy::start()->capture_wc_logger();
        $this->log->gateway_logging_off();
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
    public function test_a_temporary_failure_keeps_the_settings_and_is_logged(array $reply): void
    {
        $this->api_answers($reply);

        self::assertFalse(PayplugWoocommerceHelper::get_account_data_from_options());
        self::assertNotFalse(get_option(self::SETTINGS), 'The settings must not be deleted.');
        self::assertCount(1, $this->log->entries);
        self::assertSame('error', $this->log->entries[0]['level']);
        self::assertSame(['source' => 'payplug_gateway'], $this->log->entries[0]['context']);
    }

    public function temporary_failures(): array
    {
        return [
            'API unreachable' => [self::UNREACHABLE],
            'server error' => [self::SERVER_ERROR],
            'service unavailable' => [['body' => '<html>503</html>', 'status' => 503]],
            'reply that is not JSON' => [['body' => '<html>OK</html>', 'status' => 200]],
            'not found' => [['body' => '{"object":"error"}', 'status' => 404]],
            '403 that does not come from the API' => [['body' => '<html>Forbidden by proxy</html>', 'status' => 403]],
        ];
    }

    public function test_the_log_gives_the_message_when_the_failure_has_no_error_object(): void
    {
        $this->api_answers(self::UNREACHABLE);

        PayplugWoocommerceHelper::get_account_data_from_options();

        self::assertStringContainsString('Could not resolve host', $this->log->entries[0]['message']);
    }

    public function test_the_account_readers_cope_with_missing_account_data(): void
    {
        $this->api_answers(self::UNREACHABLE);

        self::assertFalse(PayplugWoocommerceHelper::show_oney_popup());
        self::assertFalse(PayplugWoocommerceHelper::is_oney_available());
        self::assertFalse(PayplugWoocommerceHelper::generic_get_account_data_from_options('american_express'));
    }

    /**
     * @dataProvider refused_keys
     */
    public function test_a_refused_key_logs_the_merchant_out_without_ending_the_request(int $status): void
    {
        $this->api_answers(['body' => '{"object":"error","message":"refused"}', 'status' => $status]);

        $response = $this->capture_ajax(static function (): void {
            PayplugWoocommerceHelper::get_account_data_from_options();
        });

        self::assertSame(['status' => null, 'body' => null, 'died' => false], $response);
        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
        self::assertCount(1, $this->log->entries);
        self::assertStringContainsString('refused', $this->log->entries[0]['message']);
    }

    public function refused_keys(): array
    {
        return ['unauthorized' => [401], 'forbidden' => [403]];
    }

    /**
     * @dataProvider replies_that_cache_nothing
     */
    public function test_the_api_is_not_called_again_for_a_minute(array $reply): void
    {
        $this->api_answers($reply);

        PayplugWoocommerceHelper::get_account_data_from_options();
        PayplugWoocommerceHelper::get_account_data_from_options();

        self::assertSame(1, $this->requests);
        self::assertFalse(get_transient(self::ACCOUNT_KEY));
        $timeout = (int) get_option('_transient_timeout_' . self::RETRY_KEY);
        self::assertGreaterThan(time(), $timeout);
        self::assertLessThanOrEqual(time() + MINUTE_IN_SECONDS, $timeout);
    }

    public function replies_that_cache_nothing(): array
    {
        return [
            'API unreachable' => [self::UNREACHABLE],
            'server error' => [self::SERVER_ERROR],
            'empty account' => [['body' => '{}', 'status' => 200]],
            'JSON string' => [['body' => '"OK"', 'status' => 200]],
            'error object with status 200' => [['body' => '{"object":"error"}', 'status' => 200]],
        ];
    }

    public function test_the_api_is_called_again_once_the_delay_is_over(): void
    {
        $this->api_answers(self::SERVER_ERROR);
        PayplugWoocommerceHelper::get_account_data_from_options();
        delete_transient(self::RETRY_KEY);
        $this->api_answers(self::ACCOUNT);

        self::assertSame('acc_1', PayplugWoocommerceHelper::get_account_data_from_options()['id']);
        self::assertSame(2, $this->requests);
    }

    public function test_a_new_key_is_not_delayed(): void
    {
        $this->api_answers(self::SERVER_ERROR);
        PayplugWoocommerceHelper::get_account_data_from_options();
        $this->connect('sk_live_other_token');
        $this->api_answers(self::ACCOUNT);

        self::assertSame('acc_1', PayplugWoocommerceHelper::get_account_data_from_options()['id']);
        self::assertSame(2, $this->requests);
    }

    public function test_the_delay_does_not_store_the_key(): void
    {
        $this->api_answers(self::SERVER_ERROR);

        PayplugWoocommerceHelper::get_account_data_from_options();

        self::assertNotFalse(get_transient(self::RETRY_KEY));
        self::assertStringNotContainsString(self::TOKEN, (string) get_transient(self::RETRY_KEY));
    }

    public function test_a_successful_reply_is_cached_without_a_delay(): void
    {
        $this->api_answers(self::ACCOUNT);

        PayplugWoocommerceHelper::get_account_data_from_options();
        $account = PayplugWoocommerceHelper::get_account_data_from_options();

        self::assertSame('acc_1', $account['id']);
        self::assertSame(1, $this->requests);
        self::assertFalse(get_transient(self::RETRY_KEY));
        self::assertSame([], $this->log->entries);
    }

    private function connect(string $token): void
    {
        update_option(self::SETTINGS, [
            'mode' => true,
            'api_key' => wp_json_encode(['live' => $token]),
            'jwt' => '{}',
            'oauth_client_data' => '{}',
        ]);
    }

    /**
     * Make the SDK answer every request with the same reply, and count the requests.
     *
     * @param array{body:mixed, status:int, errno?:int, error?:string} $reply
     */
    private function api_answers(array $reply): void
    {
        $request = \Mockery::mock(IHttpRequest::class, [
            'setopt' => true,
            'getinfo' => $reply['status'],
            'errno' => $reply['errno'] ?? 0,
            'error' => $reply['error'] ?? '',
            'close' => null,
        ]);
        $request->shouldReceive('exec')->andReturnUsing(function () use ($reply) {
            ++$this->requests;

            return $reply['body'];
        });
        HttpClient::$REQUEST_HANDLER = $request;
    }

    private function delete_transients(): void
    {
        delete_transient(self::ACCOUNT_KEY);
        delete_transient(self::RETRY_KEY);
        // payplug_logout() writes this one once the settings are deleted.
        delete_transient('payplug_config_test');
    }
}
