<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Exception\ConfigurationException;
use Payplug\Exception\ConfigurationNotSetException;
use Payplug\Notification;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Gateway\PayplugApi;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\SdkHttpFake;
use Payplug\PayplugWoocommerce\Traits\ServiceGetter;
use PHPUnit\Framework\TestCase;

class PayplugApi_test extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const SETUP_URI = 'https://shop.test/wp-admin/admin.php?page=wc-settings&tab=checkout&section=payplug&payplug_setup_nonce=abc';
    private const CALLBACK_URI = 'https://shop.test/wp-admin/admin.php?page=wc-settings&tab=checkout&section=payplug';

    private const TOKEN_PATH = '/oauth2/token';
    private const TOKEN_RETRY_KEYS = ['payplug_token_test_retry', 'payplug_token_live_retry'];

    private $log_enabled_property;

    private $previous_log_enabled;

    private $previous_handler;

    protected function setUp(): void
    {
        parent::setUp();
        array_map('delete_transient', self::TOKEN_RETRY_KEYS);
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        Payplug::setDefaultConfiguration(null);
    }

    protected function tearDown(): void
    {
        $reset_logger = fn () => new \WC_Logger();
        add_filter('woocommerce_logging_class', $reset_logger);
        wc_get_logger();
        remove_filter('woocommerce_logging_class', $reset_logger);
        if (null !== $this->log_enabled_property) {
            $this->log_enabled_property->setValue(null, $this->previous_log_enabled);
        }
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        array_map('delete_transient', self::TOKEN_RETRY_KEYS);
        delete_option('woocommerce_payplug_settings');
        Payplug::setDefaultConfiguration(null);
        parent::tearDown();
    }

    public function test_retrieve_register_url_uses_distinct_setup_and_callback_uris(): void
    {
        $api = $this->api_expecting_register_url_params([self::SETUP_URI, self::CALLBACK_URI]);

        self::assertSame('https://portal.test/register', $api->retrieve_register_url(self::SETUP_URI, self::CALLBACK_URI));
    }

    public function test_retrieve_register_url_with_one_argument_reuses_it_for_both(): void
    {
        $api = $this->api_expecting_register_url_params([self::CALLBACK_URI, self::CALLBACK_URI]);

        self::assertSame('https://portal.test/register', $api->retrieve_register_url(self::CALLBACK_URI));
    }

    public function test_init_uses_the_token_of_the_current_mode(): void
    {
        update_option('woocommerce_payplug_settings', [
            'mode' => false,
            'api_key' => '{"test":"sk_test_x","live":"sk_live_x"}',
            'jwt' => '{}',
        ]);

        $api = new PayplugApi($this->gateway_stub());
        $api->init();

        $this->assertSame('sk_test_x', $this->default_token());
        $this->assertSame('sk_test_x', $api->get_current_bearer_token());
        $this->assertNotEmpty(get_option('woocommerce_payplug_settings'));
    }

    /**
     * @dataProvider modes
     */
    public function test_init_logs_the_merchant_out_without_throwing_when_the_current_mode_has_no_token(bool $live): void
    {
        update_option('woocommerce_payplug_settings', $this->oauth_settings_without_token($live));

        $api = new PayplugApi($this->gateway_stub());
        $api->init();

        $this->assertSame('', $api->get_current_bearer_token());
        $this->assertNull($this->default_token());
        $this->assertFalse(get_option('woocommerce_payplug_settings'));
    }

    /**
     * @dataProvider modes
     */
    public function test_init_logs_why_the_merchant_is_logged_out_even_when_debug_logging_is_off(bool $live): void
    {
        update_option('woocommerce_payplug_settings', $this->oauth_settings_without_token($live));
        $this->log_enabled_property = new \ReflectionProperty(PayplugGateway::class, 'log_enabled');
        $this->log_enabled_property->setAccessible(true);
        $this->previous_log_enabled = $this->log_enabled_property->getValue();
        $this->log_enabled_property->setValue(null, false);
        $logger = $this->capture_wc_logs();

        $api = new PayplugApi($this->gateway_stub());
        $api->init();

        $mode = $live ? 'live' : 'test';
        $logout_entries = array_values(array_filter($logger->entries, fn (array $entry) => false !== strpos($entry['message'], sprintf('No PayPlug token for the %s mode, logging the merchant out', $mode))));
        $this->assertCount(1, $logout_entries);
        $this->assertSame('error', $logout_entries[0]['level']);
        $this->assertSame('payplug_gateway', $logout_entries[0]['context']['source']);
    }

    public function modes(): array
    {
        return [
            'test mode' => [false],
            'live mode' => [true],
        ];
    }

    /**
     * @dataProvider modes
     */
    public function test_init_uses_the_refreshed_jwt_when_the_current_token_is_missing(bool $live): void
    {
        $mode = $live ? 'live' : 'test';
        $other_mode = $live ? 'test' : 'live';
        update_option('woocommerce_payplug_settings', $this->oauth_settings_with_client_only($live));
        $http = $this->token_endpoint_answers(['body' => '{"access_token":"fresh_jwt","expires_in":300}', 'status' => 200]);

        $api = new PayplugApi($this->gateway_stub());
        $api->init();

        $this->assertSame('fresh_jwt', $this->default_token());
        $this->assertSame('fresh_jwt', $api->get_current_bearer_token());
        $this->assertSame(1, $http->count(self::TOKEN_PATH));
        $stored = get_option('woocommerce_payplug_settings');
        $this->assertSame('fresh_jwt', json_decode($stored['api_key'], true)[$mode]);
        $this->assertSame('fresh_jwt', json_decode($stored['jwt'], true)[$mode]['access_token']);
        $this->assertSame($other_mode . '_jwt', json_decode($stored['api_key'], true)[$other_mode]);
    }

    /**
     * @dataProvider modes
     */
    public function test_init_logs_the_merchant_out_without_throwing_when_the_jwt_refresh_is_refused(bool $live): void
    {
        update_option('woocommerce_payplug_settings', $this->oauth_settings_with_client_only($live));
        $http = $this->token_endpoint_answers(['body' => '{"error":"invalid_client"}', 'status' => 401]);
        $logger = $this->capture_wc_logs();

        $api = new PayplugApi($this->gateway_stub());
        $api->init();

        $this->assertSame('', $api->get_current_bearer_token());
        $this->assertNull($this->default_token());
        $this->assertSame(1, $http->count(self::TOKEN_PATH));
        $this->assertFalse(get_option('woocommerce_payplug_settings'));
        $this->assertCount(1, $this->logout_messages($logger));
    }

    /**
     * @dataProvider token_endpoint_outages
     */
    public function test_init_keeps_the_settings_without_throwing_while_the_token_endpoint_is_down(bool $live, array $reply): void
    {
        $settings = $this->oauth_settings_with_client_only($live);
        update_option('woocommerce_payplug_settings', $settings);
        $http = $this->token_endpoint_answers($reply);
        $logger = $this->capture_wc_logs();

        $api = new PayplugApi($this->gateway_stub());
        $api->init();
        $this->assertSame($settings, get_option('woocommerce_payplug_settings'), 'The settings must not change.');

        $next_api = new PayplugApi($this->gateway_stub());
        $next_api->init();

        $this->assertSame($settings, get_option('woocommerce_payplug_settings'));
        $this->assertSame('', $api->get_current_bearer_token());
        $this->assertSame('', $next_api->get_current_bearer_token());
        $this->assertNull($this->default_token());
        $this->assertSame(1, $http->count(self::TOKEN_PATH));
        $this->assertSame([], $this->logout_messages($logger));
    }

    public function token_endpoint_outages(): array
    {
        $unreachable = ['body' => false, 'status' => 0, 'errno' => 6, 'error' => 'Could not resolve host'];

        return [
            'test mode, unreachable' => [false, $unreachable],
            'live mode, unreachable' => [true, $unreachable],
            '503 with JSON' => [true, ['body' => '{"error":"temporarily_unavailable"}', 'status' => 503]],
            '403 of a proxy' => [true, ['body' => '<html>Forbidden</html>', 'status' => 403]],
            '200 without a token' => [true, ['body' => '{"message":"maintenance"}', 'status' => 200]],
        ];
    }

    public function test_a_gateway_is_built_without_throwing_when_the_current_mode_has_no_token(): void
    {
        update_option('woocommerce_payplug_settings', $this->oauth_settings_without_token(false));

        $gateway = new PayplugGateway();

        $this->assertInstanceOf(PayplugGateway::class, $gateway);
        $this->assertFalse(get_option('woocommerce_payplug_settings'));
    }

    /**
     * An IPN reaching a site whose token is missing must not be acknowledged: PayplugIpnResponse
     * only catches UnknownAPIResourceException around Notification::treat(), so the configuration
     * error ends the request with a 5xx and PayPlug retries the notification.
     */
    public function test_an_ipn_fails_loudly_when_the_current_mode_has_no_token(): void
    {
        update_option('woocommerce_payplug_settings', $this->oauth_settings_without_token(false));
        new PayplugGateway();

        $this->expectException(ConfigurationException::class);

        Notification::treat('{"object":"payment","id":"pay_123","is_live":false}');
    }

    /**
     * Same as above during an outage of the token endpoint: the settings are kept, the notification is not acknowledged.
     */
    public function test_an_ipn_fails_loudly_while_the_token_endpoint_is_down(): void
    {
        $settings = $this->oauth_settings_with_client_only(true);
        update_option('woocommerce_payplug_settings', $settings);
        $this->token_endpoint_answers(['body' => false, 'status' => 0, 'errno' => 6, 'error' => 'Could not resolve host']);
        new PayplugGateway();
        $this->assertSame($settings['oauth_client_data'], get_option('woocommerce_payplug_settings')['oauth_client_data'] ?? null);

        $this->expectException(ConfigurationException::class);

        Notification::treat('{"object":"payment","id":"pay_123","is_live":true}');
    }

    /**
     * OAuth2 account in the given mode whose token and client data for that mode are gone:
     * the JWT entry still marks the merchant as logged in, but nothing resolves a token.
     */
    private function oauth_settings_without_token(bool $live): array
    {
        $other_mode = $live ? 'test' : 'live';

        return [
            'enabled' => true,
            'mode' => $live,
            'api_key' => sprintf('{"%1$s":"%1$s_jwt"}', $other_mode),
            'jwt' => '{"live":{"access_token":"live_jwt"},"test":{"access_token":"test_jwt"}}',
            'oauth_client_data' => sprintf('{"%1$s":{"client_id":"id_%1$s","client_secret":"secret_%1$s"}}', $other_mode),
        ];
    }

    /**
     * OAuth2 account in the given mode that has its client data but neither a key nor a JWT for that mode.
     */
    private function oauth_settings_with_client_only(bool $live): array
    {
        $other_mode = $live ? 'test' : 'live';

        return array_merge($this->oauth_settings_without_token($live), [
            'jwt' => sprintf('{"%1$s":{"access_token":"%1$s_jwt"}}', $other_mode),
            'oauth_client_data' => '{"live":{"client_id":"id_live","client_secret":"secret_live"},"test":{"client_id":"id_test","client_secret":"secret_test"}}',
        ]);
    }

    private function capture_wc_logs(): \WC_Logger
    {
        $logger = new class () extends \WC_Logger {
            public $entries = [];

            public function log($level, $message, $context = []): void
            {
                $this->entries[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $use_logger = fn () => $logger;
        add_filter('woocommerce_logging_class', $use_logger);
        wc_get_logger();
        remove_filter('woocommerce_logging_class', $use_logger);

        return $logger;
    }

    private function default_token(): ?string
    {
        try {
            return Payplug::getDefaultConfiguration()->getToken();
        } catch (ConfigurationNotSetException $e) {
            return null;
        }
    }

    private function gateway_stub()
    {
        return new class () {
            use ServiceGetter;
        };
    }

    private function token_endpoint_answers(array $reply): SdkHttpFake
    {
        return HttpClient::$REQUEST_HANDLER = new SdkHttpFake([self::TOKEN_PATH => [$reply]]);
    }

    /**
     * @return string[]
     */
    private function logout_messages(\WC_Logger $logger): array
    {
        return preg_grep('/logging the merchant out/', array_column($logger->entries, 'message'));
    }

    private function api_expecting_register_url_params(array $params): PayplugApi
    {
        $api = \Mockery::mock(PayplugApi::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $api->shouldReceive('do_request_with_fallback')
            ->once()
            ->with('\Payplug\Authentication::getRegisterUrl', $params)
            ->andReturn('https://portal.test/register');

        return $api;
    }
}
