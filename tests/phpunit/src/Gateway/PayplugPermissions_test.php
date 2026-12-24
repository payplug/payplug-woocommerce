<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Core\IHttpRequest;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugPermissions;
use Payplug\PayplugWoocommerce\Service\Configuration;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use PHPUnit\Framework\TestCase;

class PayplugPermissions_test extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const SETTINGS = 'woocommerce_payplug_settings';
    private const LIVE_KEY = 'payplug_permission_live';
    private const TEST_KEY = 'payplug_permission_test';
    private const LIVE_RETRY = 'payplug_permission_live_retry';
    private const TEST_RETRY = 'payplug_permission_test_retry';
    private const TOKEN = 'sk_live_x';
    private const ACCOUNT = '{"id":"acc_1","permissions":{"use_live_mode":true,"can_save_cards":true}}';
    private const API_ERROR = '{"object":"error","message":"Details from the API"}';
    private const CONNECTION_FAILURE = [0, false, 7, 'Could not resolve host'];

    /**
     * @var IHttpRequest
     */
    private $http;

    /**
     * @var GatewayLogSpy
     */
    private $log;

    private $previous_handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->delete_transients();
        $this->use_mode(true);
        $this->log = GatewayLogSpy::start();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        $this->http = $this->http_double();
        HttpClient::$REQUEST_HANDLER = $this->http;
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
    public function test_a_temporary_failure_keeps_the_settings_and_delays_the_next_call(array $response, string $logged): void
    {
        $settings = get_option(self::SETTINGS);
        $this->http->responses = [$response];

        $permissions = $this->load();

        self::assertSame([], $permissions->get_permissions());
        self::assertFalse($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertSame($settings, get_option(self::SETTINGS));
        self::assertFalse(get_transient(self::LIVE_KEY));
        self::assertSame(hash('sha256', self::TOKEN), get_transient(self::LIVE_RETRY));
        self::assertEqualsWithDelta(time() + 60, (int) get_option('_transient_timeout_' . self::LIVE_RETRY), 5);
        self::assertCount(1, $this->log->entries);
        self::assertSame('error', $this->log->entries[0]['level']);
        self::assertStringStartsWith('Account request error from PayPlug API : ', $this->log->entries[0]['message']);
        self::assertStringContainsString($logged, $this->log->entries[0]['message']);
    }

    public function temporary_failures(): array
    {
        return [
            'connection failure' => [self::CONNECTION_FAILURE, 'Could not resolve host'],
            '500' => [[500, self::API_ERROR], 'Details from the API'],
            '503' => [[503, self::API_ERROR], 'Details from the API'],
            '503 with an HTML body' => [[503, '<html>Maintenance</html>'], 'Unexpected server error during the request.'],
            '404' => [[404, self::API_ERROR], 'Details from the API'],
            '200 with an HTML body' => [[200, '<html>Maintenance</html>'], 'API response is not valid JSON.'],
        ];
    }

    /**
     * @dataProvider refused_keys
     */
    public function test_a_refused_key_logs_the_merchant_out(array $response, string $logged): void
    {
        $this->http->responses = [$response];

        $permissions = $this->load();

        self::assertSame([], $permissions->get_permissions());
        self::assertFalse(get_option(self::SETTINGS));
        self::assertFalse(get_transient(self::LIVE_RETRY));
        self::assertStringContainsString($logged, $this->log->entries[0]['message']);
    }

    public function refused_keys(): array
    {
        return [
            '401' => [[401, self::API_ERROR], 'Details from the API'],
            '403' => [[403, self::API_ERROR], 'Details from the API'],
            '403 with an HTML body' => [[403, '<html>Forbidden</html>'], 'Forbidden error.'],
        ];
    }

    public function test_no_call_is_made_during_the_delay(): void
    {
        $this->http->responses = [self::CONNECTION_FAILURE, [200, self::ACCOUNT]];
        $this->load();

        $permissions = $this->load();

        self::assertCount(1, $this->http->tokens);
        self::assertSame([], $permissions->get_permissions());
    }

    public function test_the_call_resumes_after_the_delay_and_the_permissions_are_cached(): void
    {
        $this->http->responses = [self::CONNECTION_FAILURE, [200, self::ACCOUNT]];
        $this->load();
        update_option('_transient_timeout_' . self::LIVE_RETRY, time() - 1);

        $permissions = $this->load();

        self::assertCount(2, $this->http->tokens);
        self::assertTrue($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertSame($permissions->get_permissions(), get_transient(self::LIVE_KEY));
    }

    public function test_another_token_is_not_delayed(): void
    {
        $this->http->responses = [self::CONNECTION_FAILURE, [200, self::ACCOUNT]];
        $this->load();

        $permissions = $this->load('refreshed_token');

        self::assertSame([self::TOKEN, 'refreshed_token'], $this->http->tokens);
        self::assertTrue($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
    }

    public function test_a_failure_in_live_mode_does_not_delay_the_test_mode(): void
    {
        $this->http->responses = [self::CONNECTION_FAILURE, [200, self::ACCOUNT]];
        $this->load();
        $this->use_mode(false);

        $permissions = $this->load();

        self::assertCount(2, $this->http->tokens);
        self::assertTrue($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertNotEmpty(get_transient(self::TEST_KEY));
        self::assertFalse(get_transient(self::TEST_RETRY));
    }

    public function test_an_empty_token_makes_no_call_and_does_not_log_the_merchant_out(): void
    {
        $settings = get_option(self::SETTINGS);

        $permissions = $this->load('');

        self::assertSame([], $this->http->tokens);
        self::assertFalse($permissions->has_permissions(PayplugPermissions::SAVE_CARD));
        self::assertFalse(get_transient(self::LIVE_RETRY));
        self::assertSame($settings, get_option(self::SETTINGS));
    }

    public function test_the_permissions_are_cached_for_a_day(): void
    {
        $this->http->responses = [[200, self::ACCOUNT]];

        $this->load();
        $permissions = $this->load();

        self::assertCount(1, $this->http->tokens);
        self::assertSame(['use_live_mode' => true, 'can_save_cards' => true], $permissions->get_permissions());
        self::assertSame($permissions->get_permissions(), get_transient(self::LIVE_KEY));
        self::assertEqualsWithDelta(time() + DAY_IN_SECONDS, (int) get_option('_transient_timeout_' . self::LIVE_KEY), 5);
        self::assertFalse(get_transient(self::LIVE_RETRY));
        self::assertSame([], $this->log->entries);
    }

    public function test_clear_permissions_ends_the_delay_when_no_permissions_are_cached(): void
    {
        $this->http->responses = [self::CONNECTION_FAILURE, [200, self::ACCOUNT]];

        self::assertFalse($this->load()->clear_permissions());
        self::assertFalse(get_transient(self::LIVE_RETRY));

        $this->load();
        self::assertCount(2, $this->http->tokens);
    }

    public function test_clear_permissions_deletes_the_cached_permissions_and_the_delay(): void
    {
        set_transient(self::LIVE_KEY, ['can_save_cards' => true], DAY_IN_SECONDS);
        set_transient(self::LIVE_RETRY, hash('sha256', self::TOKEN), MINUTE_IN_SECONDS);

        self::assertTrue($this->load()->clear_permissions());
        self::assertFalse(get_transient(self::LIVE_KEY));
        self::assertFalse(get_transient(self::LIVE_RETRY));
    }

    private function load(string $token = self::TOKEN): PayplugPermissions
    {
        $gateway = \Mockery::mock(PayplugGateway::class);
        $gateway->shouldReceive('get_configuration')->andReturn(new Configuration());

        return new PayplugPermissions($gateway, $token);
    }

    private function use_mode(bool $live): void
    {
        update_option(self::SETTINGS, [
            'enabled' => true,
            'mode' => $live,
            'api_key' => '{"live":"sk_live_x","test":"sk_test_x"}',
            'jwt' => '{}',
        ]);
    }

    private function delete_transients(): void
    {
        array_map('delete_transient', [self::LIVE_KEY, self::TEST_KEY, self::LIVE_RETRY, self::TEST_RETRY]);
    }

    /**
     * Request handler of the PayPlug SDK: answers from a queue of [status, body, curl error number,
     * curl error message] and records the token of each call.
     */
    private function http_double(): IHttpRequest
    {
        return new class () implements IHttpRequest {
            /**
             * @var array[]
             */
            public $responses = [];

            /**
             * @var string[]
             */
            public $tokens = [];

            private $current = [];

            public function setopt($option, $value)
            {
                if (CURLOPT_HTTPHEADER === $option) {
                    $this->tokens[] = str_replace('Authorization: Bearer ', '', current(preg_grep('/^Authorization: /', $value)));
                }

                return true;
            }

            public function exec()
            {
                $this->current = array_shift($this->responses) + [2 => 0, 3 => ''];

                return $this->current[1];
            }

            public function getinfo($option)
            {
                return $this->current[0];
            }

            public function errno()
            {
                return $this->current[2];
            }

            public function error()
            {
                return $this->current[3];
            }

            public function close(): void
            {
            }
        };
    }
}
