<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Exception\HttpException;
use Payplug\Exception\UnauthorizedException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Gateway\PayplugApi;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugPermissions;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;
use Payplug\PayplugWoocommerce\PayplugWoocommerceRequest;
use Payplug\PayplugWoocommerce\Service\Api;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\SdkHttpFake;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\WooCommerceAjaxFixtures;
use PHPUnit\Framework\TestCase;

/**
 * What happens to the settings when the API refuses the key, in the places that may log the merchant out: the
 * account read, the permissions read, the requests of PayplugApi and the payment loaded by the checkout.
 */
class RefusedKeyLogout_test extends TestCase
{
    use MockeryPHPUnitIntegration;
    use WooCommerceAjaxFixtures;

    private const SETTINGS = 'woocommerce_payplug_settings';
    private const TOKEN_PATH = '/oauth2/token';
    private const ACCOUNT_PATH = '/v1/account';
    private const PAYMENT_PATH = '/v1/payments';
    private const LOADED_PAYMENT_PATH = '/v1/payments/pay_test_1';
    private const TOKEN_RETRY_KEY = 'payplug_token_live_retry';
    private const OLD_TOKEN = 'old_access_token';
    private const NEW_TOKEN = 'new_access_token';
    private const CLIENT_ID = 'client_id_test';
    private const CLIENT_SECRET = 'client_secret_test';
    private const TRANSIENTS = [
        'payplug_config_live',
        'payplug_config_live_retry',
        'payplug_config_test',
        'payplug_permission_live',
        'payplug_permission_live_retry',
        self::TOKEN_RETRY_KEY,
    ];

    private const REFUSED = ['body' => '{"object":"error","message":"refused"}', 'status' => 401];
    private const API_DOWN = ['body' => '{"object":"error"}', 'status' => 503];
    private const ACCOUNT = ['body' => '{"id":"acc_1","country":"FR","permissions":{"can_save_cards":true}}', 'status' => 200];
    private const PAYMENT = ['body' => '{"object":"payment","id":"pay_test_1"}', 'status' => 201];
    private const NEW_JWT = ['body' => '{"access_token":"new_access_token","expires_in":300,"token_type":"bearer"}', 'status' => 200];
    private const INVALID_CLIENT = ['body' => '{"error":"invalid_client"}', 'status' => 401];
    private const UNREACHABLE = ['body' => false, 'status' => 0, 'errno' => 6, 'error' => 'Could not resolve host'];

    /**
     * @var GatewayLogSpy logger returned by wc_get_logger()
     */
    private $log;

    /**
     * @var mixed
     */
    private $previous_handler;

    /**
     * @var array|null JSON answer sent to the browser while a payment was loaded
     */
    private $response;

    protected function setUp(): void
    {
        parent::setUp();
        array_map('delete_transient', self::TRANSIENTS);
        $this->log = GatewayLogSpy::start()->capture_wc_logger();
        $this->log->gateway_logging_off();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        $this->connect_with_jwt_expiring_in(-60);
    }

    protected function tearDown(): void
    {
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        $this->log->stop();
        array_map('delete_transient', self::TRANSIENTS);
        delete_option(self::SETTINGS);
        Payplug::setDefaultConfiguration(null);
        parent::tearDown();
    }

    /**
     * @dataProvider token_endpoint_outages
     */
    public function test_an_expired_jwt_keeps_the_settings_while_the_token_endpoint_is_down(string $place, array $token_reply): void
    {
        $api = $this->api_answers(self::REFUSED, $token_reply);

        $this->request_from($place);

        self::assertNotFalse(get_option(self::SETTINGS), 'The settings must not be deleted.');
        self::assertSame(1, $api->count(self::TOKEN_PATH));
        self::assertSame(1, $api->count($this->path($place)));
        self::assertCount(1, preg_grep('/^PayPlug token request error/', array_column($this->log->entries, 'message')));
    }

    public function token_endpoint_outages(): array
    {
        return $this->in_each_place([
            'unreachable' => self::UNREACHABLE,
            '503 with JSON' => ['body' => '{"error":"temporarily_unavailable"}', 'status' => 503],
            '403 of a proxy' => ['body' => '<html>Forbidden</html>', 'status' => 403],
            '200 that is not JSON' => ['body' => '<html>OK</html>', 'status' => 200],
            '200 without a token' => ['body' => '{"message":"maintenance"}', 'status' => 200],
        ]);
    }

    /**
     * @dataProvider token_endpoint_refusals
     */
    public function test_an_expired_jwt_logs_out_when_the_token_endpoint_refuses_the_client(string $place, array $token_reply): void
    {
        $api = $this->api_answers(self::REFUSED, $token_reply);

        $this->request_from($place);

        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
        self::assertSame(1 + $this->own_renewals($place), $api->count(self::TOKEN_PATH));
    }

    public function token_endpoint_refusals(): array
    {
        return $this->in_each_place([
            'invalid_client' => self::INVALID_CLIENT,
            '400' => ['body' => '{"error":"unauthorized_client"}', 'status' => 400],
            '403' => ['body' => '{"error":"access_denied"}', 'status' => 403],
        ]);
    }

    /**
     * @dataProvider places
     */
    public function test_an_unexpired_jwt_that_is_refused_logs_out(string $place): void
    {
        $this->connect_with_jwt_expiring_in(HOUR_IN_SECONDS);
        $this->api_answers(self::REFUSED, self::NEW_JWT);

        $this->request_from($place);

        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
    }

    /**
     * @dataProvider places
     */
    public function test_a_classic_key_that_is_refused_logs_out_without_a_token_request(string $place): void
    {
        update_option(self::SETTINGS, [
            'mode' => true,
            'api_key' => wp_json_encode(['live' => 'sk_live_key']),
            'jwt' => '{}',
        ]);
        $api = $this->api_answers(self::REFUSED, self::UNREACHABLE);

        $this->request_from($place, 'sk_live_key');

        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
        self::assertSame(0, $api->count(self::TOKEN_PATH));
    }

    /**
     * @dataProvider places
     */
    public function test_a_failure_that_is_not_a_refusal_asks_no_extra_token(string $place): void
    {
        $api = $this->api_answers(self::API_DOWN, self::INVALID_CLIENT);

        $this->request_from($place);

        self::assertNotFalse(get_option(self::SETTINGS), 'The settings must not be deleted.');
        self::assertSame($this->own_renewals($place), $api->count(self::TOKEN_PATH));
    }

    /**
     * @dataProvider reads
     */
    public function test_a_read_stores_the_new_jwt_and_the_next_read_uses_it(string $place): void
    {
        $token_replies = array_merge(array_fill(0, $this->own_renewals($place), self::INVALID_CLIENT), [self::NEW_JWT]);
        $api = $this->fake([self::ACCOUNT_PATH => [self::REFUSED, self::ACCOUNT], self::TOKEN_PATH => $token_replies]);

        $this->request_from($place);
        $settings = get_option(self::SETTINGS);
        $this->request_from($place, self::NEW_TOKEN);

        self::assertSame(self::NEW_TOKEN, json_decode($settings['api_key'], true)['live']);
        self::assertSame(self::NEW_TOKEN, json_decode($settings['jwt'], true)['live']['access_token']);
        self::assertGreaterThan(time(), json_decode($settings['jwt'], true)['live']['expires_date']);
        self::assertSame('test_token', json_decode($settings['api_key'], true)['test']);
        self::assertSame(
            ['Authorization: Bearer ' . self::OLD_TOKEN, 'Authorization: Bearer ' . self::NEW_TOKEN],
            $api->requests[self::ACCOUNT_PATH]
        );
    }

    /**
     * @dataProvider reads
     */
    public function test_a_read_is_paused_while_the_token_endpoint_is_down(string $place): void
    {
        $api = $this->api_answers(self::REFUSED, self::UNREACHABLE);

        $this->request_from($place);
        $this->request_from($place);

        self::assertSame(1, $api->count(self::ACCOUNT_PATH));
    }

    /**
     * @dataProvider token_outages
     */
    public function test_the_token_endpoint_is_asked_once_a_minute_during_an_outage(array $token_reply): void
    {
        $api = $this->api_answers(self::REFUSED, $token_reply);

        $tokens = [(new Api())->get_bearer_token('live'), (new Api())->get_bearer_token('live')];
        $renewed = (new Api())->renew_jwt('live');

        self::assertSame([self::OLD_TOKEN, self::OLD_TOKEN], $tokens);
        self::assertNull($renewed);
        self::assertSame(1, $api->count(self::TOKEN_PATH));
        $timeout = (int) get_option('_transient_timeout_' . self::TOKEN_RETRY_KEY);
        self::assertGreaterThan(time(), $timeout);
        self::assertLessThanOrEqual(time() + MINUTE_IN_SECONDS, $timeout);
        self::assertStringNotContainsString(self::CLIENT_ID, (string) get_transient(self::TOKEN_RETRY_KEY));
        self::assertStringNotContainsString(self::CLIENT_SECRET, (string) get_transient(self::TOKEN_RETRY_KEY));
    }

    public function token_outages(): array
    {
        return ['unreachable' => [self::UNREACHABLE], '503' => [self::API_DOWN]];
    }

    public function test_a_refusal_is_not_paused(): void
    {
        $api = $this->api_answers(self::REFUSED, self::INVALID_CLIENT);

        (new Api())->get_bearer_token('live');

        self::assertFalse(get_transient(self::TOKEN_RETRY_KEY));
        self::assertTrue((new Api())->is_logout_required(new UnauthorizedException('', self::REFUSED['body'], 401), 'live'));
        self::assertSame(2, $api->count(self::TOKEN_PATH));
    }

    public function test_the_jwt_is_renewed_once_the_pause_is_over(): void
    {
        $api = $this->fake([self::TOKEN_PATH => [self::UNREACHABLE, self::NEW_JWT]]);
        $service = new Api();
        $service->get_bearer_token('live');
        delete_transient(self::TOKEN_RETRY_KEY);

        self::assertSame(self::NEW_TOKEN, $service->get_bearer_token('live'));
        self::assertSame(self::NEW_TOKEN, $service->get_bearer_token('live'));
        self::assertSame(2, $api->count(self::TOKEN_PATH));
        self::assertFalse(get_transient(self::TOKEN_RETRY_KEY));
    }

    public function test_another_client_is_not_paused(): void
    {
        $this->fake([self::TOKEN_PATH => [self::UNREACHABLE, self::NEW_JWT]]);
        (new Api())->get_bearer_token('live');
        $this->connect_with_jwt_expiring_in(-60, 'other_client_id');

        self::assertSame(self::NEW_TOKEN, (new Api())->get_bearer_token('live'));
    }

    public function test_a_login_is_not_paused(): void
    {
        $this->fake([self::TOKEN_PATH => [self::UNREACHABLE, self::NEW_JWT]]);
        (new Api())->get_bearer_token('live');

        self::assertSame(self::NEW_TOKEN, (new Api())->generate_jwt(self::CLIENT_ID, self::CLIENT_SECRET)['access_token']);
        self::assertSame(self::NEW_TOKEN, (new Api())->generate_jwt_one_shot('code', 'https://shop.test', self::CLIENT_ID, 'verifier')['access_token']);
    }

    public function test_a_loaded_payment_uses_the_new_jwt(): void
    {
        $this->connect_with_jwt_expiring_in(HOUR_IN_SECONDS);
        $api = $this->fake([self::LOADED_PAYMENT_PATH => [self::REFUSED, self::PAYMENT], self::TOKEN_PATH => [self::NEW_JWT]]);

        $payment = $this->request_from('loaded payment');

        self::assertSame('pay_test_1', $payment->id);
        self::assertNull($this->response['body']);
        self::assertSame(1, $api->count(self::TOKEN_PATH));
        self::assertSame(
            ['Authorization: Bearer ' . self::OLD_TOKEN, 'Authorization: Bearer ' . self::NEW_TOKEN],
            $api->requests[self::LOADED_PAYMENT_PATH]
        );
    }

    /**
     * @dataProvider loaded_payment_outages
     */
    public function test_a_payment_that_cannot_be_loaded_during_an_outage_keeps_the_settings(array $payment_replies, array $token_reply): void
    {
        $this->connect_with_jwt_expiring_in(HOUR_IN_SECONDS);
        $this->fake([self::LOADED_PAYMENT_PATH => $payment_replies, self::TOKEN_PATH => [$token_reply]]);

        $payment = $this->request_from('loaded payment');

        self::assertNull($payment);
        self::assertNotFalse(get_option(self::SETTINGS), 'The settings must not be deleted.');
        self::assertFalse($this->response['body']['success']);
        self::assertEmpty($this->response['body']['data'] ?? null, 'The payment may have succeeded: no message must tell the shopper to pay again.');
    }

    public function loaded_payment_outages(): array
    {
        return [
            'no answer to the renewal' => [[self::REFUSED], self::UNREACHABLE],
            '503 on the retry' => [[self::REFUSED, self::API_DOWN], self::NEW_JWT],
            'unreachable on the retry' => [[self::REFUSED, self::UNREACHABLE], self::NEW_JWT],
        ];
    }

    /**
     * @dataProvider loaded_payment_refusals
     */
    public function test_a_loaded_payment_that_is_refused_tells_the_browser_about_the_logout(array $token_reply): void
    {
        $this->connect_with_jwt_expiring_in(HOUR_IN_SECONDS);
        $this->api_answers(self::REFUSED, $token_reply);

        $this->request_from('loaded payment');

        self::assertFalse(get_option(self::SETTINGS), 'The settings must be deleted.');
        self::assertSame(
            ['success' => false, 'data' => __('You have been disconnected from the Payplug module (error 401)', 'payplug')],
            $this->response['body']
        );
    }

    public function loaded_payment_refusals(): array
    {
        return ['client refused' => [self::INVALID_CLIENT], 'new JWT refused' => [self::NEW_JWT]];
    }

    public function test_a_payment_is_created_with_the_new_jwt(): void
    {
        $api = $this->fake([self::PAYMENT_PATH => [self::REFUSED, self::PAYMENT], self::TOKEN_PATH => [self::NEW_JWT]]);

        $payment = $this->request_from('payment');

        self::assertSame('pay_test_1', $payment->id);
        self::assertNotFalse(get_option(self::SETTINGS));
        self::assertSame(1, $api->count(self::TOKEN_PATH));
        self::assertSame(
            ['Authorization: Bearer ' . self::OLD_TOKEN, 'Authorization: Bearer ' . self::NEW_TOKEN],
            $api->requests[self::PAYMENT_PATH]
        );
    }

    public function test_a_payment_refused_with_the_new_jwt_too_logs_out_after_two_attempts(): void
    {
        $api = $this->api_answers(self::REFUSED, self::NEW_JWT);

        $this->request_from('payment');

        self::assertFalse(get_option(self::SETTINGS));
        self::assertSame(2, $api->count(self::PAYMENT_PATH));
        self::assertSame(1, $api->count(self::TOKEN_PATH));
    }

    /**
     * @dataProvider places
     */
    public function test_the_log_holds_no_credential(string $place): void
    {
        $this->api_answers(self::REFUSED, self::INVALID_CLIENT);

        $this->request_from($place);

        $log = wp_json_encode($this->log->entries);
        self::assertNotEmpty($this->log->entries);
        foreach ([self::OLD_TOKEN, self::CLIENT_ID, self::CLIENT_SECRET, base64_encode(self::CLIENT_ID . ':' . self::CLIENT_SECRET)] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }

    public function places(): array
    {
        return $this->reads() + ['payment' => ['payment'], 'loaded payment' => ['loaded payment']];
    }

    public function reads(): array
    {
        return ['account' => ['account'], 'permissions' => ['permissions']];
    }

    private function in_each_place(array $token_replies): array
    {
        $cases = [];
        foreach (array_keys($this->places()) as $place) {
            foreach ($token_replies as $name => $reply) {
                $cases[$place . ', ' . $name] = [$place, $reply];
            }
        }

        return $cases;
    }

    /**
     * Number of token requests get_bearer_token() makes for an expired JWT, before the request of the place itself.
     */
    private function own_renewals(string $place): int
    {
        return in_array($place, ['account', 'loaded payment'], true) ? 1 : 0;
    }

    private function path(string $place): string
    {
        return ['payment' => self::PAYMENT_PATH, 'loaded payment' => self::LOADED_PAYMENT_PATH][$place] ?? self::ACCOUNT_PATH;
    }

    /**
     * @return \Payplug\Resource\Payment|null the payment created or loaded, if any
     */
    private function request_from(string $place, string $token = self::OLD_TOKEN)
    {
        if ('account' === $place) {
            PayplugWoocommerceHelper::get_account_data_from_options();

            return null;
        }
        if ('loaded payment' === $place) {
            return $this->load_payment();
        }

        $gateway = \Mockery::mock(PayplugGateway::class)->makePartial();
        if ('permissions' === $place) {
            new PayplugPermissions($gateway, $token);

            return null;
        }

        Payplug::init(['secretKey' => $token]);
        try {
            return (new PayplugApi($gateway))->payment_create(['amount' => 100]);
        } catch (HttpException $e) {
            return null;
        }
    }

    /**
     * @return \Payplug\Resource\Payment|null
     */
    private function load_payment()
    {
        $request = new class () extends PayplugWoocommerceRequest {
            public $payment;

            public function __construct()
            {
            }

            public function run(): void
            {
                $this->payment = $this->load_payment('pay_test_1', 1);
            }
        };
        $this->response = $this->capture_ajax([$request, 'run']);

        return $request->payment;
    }

    private function connect_with_jwt_expiring_in(int $seconds, string $client_id = self::CLIENT_ID): void
    {
        update_option(self::SETTINGS, [
            'mode' => true,
            'api_key' => wp_json_encode(['live' => self::OLD_TOKEN, 'test' => 'test_token']),
            'jwt' => wp_json_encode(['live' => ['access_token' => self::OLD_TOKEN, 'expires_date' => time() + $seconds]]),
            'oauth_client_data' => wp_json_encode(['live' => ['client_id' => $client_id, 'client_secret' => self::CLIENT_SECRET]]),
        ]);
    }

    private function api_answers(array $api_reply, array $token_reply): SdkHttpFake
    {
        return $this->fake([
            self::ACCOUNT_PATH => [$api_reply],
            self::PAYMENT_PATH => [$api_reply],
            self::LOADED_PAYMENT_PATH => [$api_reply],
            self::TOKEN_PATH => [$token_reply],
        ]);
    }

    private function fake(array $replies): SdkHttpFake
    {
        return HttpClient::$REQUEST_HANDLER = new SdkHttpFake($replies);
    }
}
