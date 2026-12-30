<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use Payplug\Core\HttpClient;
use Payplug\PayplugWoocommerce\Service\Mcp;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\SdkHttpFake;
use PHPUnit\Framework\TestCase;

class McpPaymentRefusal_test extends TestCase
{
    private const PATH = '/v1/payments';
    private const SETTINGS = 'woocommerce_payplug_settings';
    private const KEY = 'sk_test_secret';

    private $product;
    private $previous_handler;
    private $previous_settings;
    private $previous_currency;
    /** @var int[] orders created during the test */
    private $created = [];
    private $mails = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        $this->previous_settings = get_option(self::SETTINGS);
        $this->previous_currency = get_option('woocommerce_currency');
        update_option('woocommerce_currency', 'EUR');
        $this->set_api_key(wp_json_encode(['test' => self::KEY, 'live' => '']));
        $this->product = new \WC_Product_Simple();
        $this->product->set_name('Mug');
        $this->product->set_regular_price('20');
        $this->product->save();
        add_action('woocommerce_new_order', [$this, 'record_order']);
        add_filter('pre_wp_mail', [$this, 'count_mail']);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_wp_mail', [$this, 'count_mail']);
        remove_action('woocommerce_new_order', [$this, 'record_order']);
        foreach ($this->kept_orders() as $id) {
            wc_get_order($id)->delete(true);
        }
        $this->product->delete(true);
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        $this->restore_option(self::SETTINGS, $this->previous_settings);
        $this->restore_option('woocommerce_currency', $this->previous_currency);
        parent::tearDown();
    }

    public function record_order($order_id): void
    {
        $this->created[] = (int) $order_id;
    }

    public function count_mail()
    {
        ++$this->mails;

        return true;
    }

    /**
     * @dataProvider unsupportedLanguages
     */
    public function testUnsupportedLanguageCreatesNoOrder($language): void
    {
        $fake = $this->reply(201, $this->payment());

        $result = $this->create_link(['customer_address_language' => $language]);

        $this->assertSame([false, 400, null], [$result['result'], $result['code'], $result['order_id']]);
        $this->assertStringContainsString("customer_address_language. Accepted values: 'fr', 'en', 'it'", $result['message']);
        $this->assertSame(0, $fake->count(self::PATH));
        $this->assertSame([], $this->created);
    }

    public function unsupportedLanguages(): array
    {
        return [
            'unknown' => ['zz'],
            'not in the list' => ['es'],
            'name of the language' => ['french'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    /**
     * @dataProvider unusableApiKeys
     */
    public function testNoApiKeyCreatesNoOrder($api_key): void
    {
        $this->set_api_key($api_key);
        $fake = $this->reply(201, $this->payment());

        $result = $this->create_link();

        $this->assertSame([false, 401, null], [$result['result'], $result['code'], $result['order_id']]);
        $this->assertStringContainsString('API key is not configured', $result['message']);
        $this->assertSame(0, $fake->count(self::PATH));
        $this->assertSame([], $this->created);
    }

    public function unusableApiKeys(): array
    {
        return [
            'empty' => ['{"test":"","live":""}'],
            'only for the other mode' => ['{"live":"sk_live_secret"}'],
            'unreadable option' => [['test' => self::KEY]],
        ];
    }

    /**
     * @dataProvider supportedLanguages
     */
    public function testRequestWithoutPhoneNorTitleGivesALink(string $language, string $sent_language): void
    {
        $fake = $this->reply(201, $this->payment());

        $result = $this->create_link(['customer_address_language' => $language]);

        $this->assertSame([true, 'https://example.org/pay'], [$result['result'], $result['payment_url']], $result['message']);
        $this->assertSame([$result['order_id']], $this->kept_orders());
        $sent = json_decode($fake->bodies[self::PATH][0], true);
        foreach (['billing', 'shipping'] as $address) {
            $this->assertArrayNotHasKey('mobile_phone_number', $sent[$address]);
            $this->assertArrayNotHasKey('landline_phone_number', $sent[$address]);
            $this->assertSame($sent_language, $sent[$address]['language']);
        }
    }

    public function supportedLanguages(): array
    {
        return [
            'code' => ['it', 'it'],
            'uppercase code' => ['FR', 'fr'],
            'locale' => ['fr_FR', 'fr'],
            'locale with a hyphen' => [' en-GB ', 'en'],
        ];
    }

    public function testPhoneIsSent(): void
    {
        $fake = $this->reply(201, $this->payment());

        $result = $this->create_link(['customer_address_mobile_phone_number' => '0612345678']);

        $this->assertTrue($result['result'], $result['message']);
        $sent = json_decode($fake->bodies[self::PATH][0], true);
        foreach (['billing', 'shipping'] as $address) {
            $this->assertSame('+33612345678', $sent[$address]['mobile_phone_number']);
            $this->assertArrayNotHasKey('landline_phone_number', $sent[$address]);
        }
    }

    public function testRefusalLeavesNoOrderAndGivesTheReason(): void
    {
        $this->reply(400, json_encode(['object' => 'error', 'message' => 'Wrong or missing parameters (see details).', 'details' => [
            'billing' => ['language' => 'Bad <b>language</b> ' . self::KEY],
            'notification_url' => 'The notification url must use a public domain name',
        ]]));

        $result = $this->create_link();

        $this->assertSame([
            'result' => false,
            'code' => 400,
            'message' => 'PayPlug refused the payment request. Wrong or missing parameters (see details).'
                . ' language: Bad language *** notification_url: The notification url must use a public domain name',
            'order_id' => null,
            'resource_id' => null,
            'payment_url' => null,
        ], $result);
        $this->assertCount(1, $this->created);
        $this->assertSame([], $this->kept_orders());
        $this->assertSame(0, $this->mails);
    }

    /**
     * @dataProvider refusals
     */
    public function testEveryRefusalLeavesNoOrder(int $status, string $body, string $reason): void
    {
        $this->reply($status, $body);

        $result = $this->create_link();

        $this->assertSame([false, $status, null], [$result['result'], $result['code'], $result['order_id']]);
        $this->assertSame('PayPlug refused the payment request. ' . $reason, $result['message']);
        $this->assertCount(1, $this->created);
        $this->assertSame([], $this->kept_orders());
    }

    public function refusals(): array
    {
        $forbidden = 'Forbidden error. You are not allowed to access this resource.';

        return [
            'HTTP 401' => [401, '{"message":"Invalid key"}', 'Invalid key'],
            'HTTP 403 without a JSON body' => [403, '<html>blocked</html>', $forbidden],
            'HTTP 403 with an empty body' => [403, '', $forbidden],
            'HTTP 403 with text as the body' => [403, '"blocked"', $forbidden],
            'HTTP 404' => [404, '{"message":"Not found"}', 'Not found'],
            'HTTP 405' => [405, '{"message":"Not allowed"}', 'Not allowed'],
            'HTTP 422 with text as the details' => [422, '{"message":"Refused","details":"Bad amount"}', 'Refused Bad amount'],
        ];
    }

    public function testReasonIsBounded(): void
    {
        $this->reply(400, json_encode(['message' => str_repeat('é', 2000)]));

        $result = $this->create_link();

        $this->assertSame('PayPlug refused the payment request. ' . str_repeat('é', 500), $result['message']);
    }

    /**
     * @dataProvider uncertainReplies
     */
    public function testUncertainOutcomeKeepsTheOrder(array $reply): void
    {
        HttpClient::$REQUEST_HANDLER = new SdkHttpFake([self::PATH => [$reply]]);

        $result = $this->create_link();

        $this->assertFalse($result['result']);
        $this->assertSame([$result['order_id']], $this->kept_orders());
        $this->assertSame('failed', wc_get_order($result['order_id'])->get_status());
    }

    public function uncertainReplies(): array
    {
        return [
            'HTTP 408' => [['status' => 408, 'body' => '{}']],
            'HTTP 409' => [['status' => 409, 'body' => '{}']],
            'HTTP 429' => [['status' => 429, 'body' => '{}']],
            'HTTP 500' => [['status' => 500, 'body' => '{}']],
            'HTTP 502' => [['status' => 502, 'body' => '<html></html>']],
            'cut connection with a 400 status' => [['status' => 400, 'body' => false, 'errno' => 56, 'error' => 'reset']],
            'timeout' => [['status' => 0, 'body' => false, 'errno' => 28, 'error' => 'timeout']],
            'unreadable 201' => [['status' => 201, 'body' => 'oops']],
            'no payment id' => [['status' => 201, 'body' => '{"object":"payment"}']],
        ];
    }

    public function testExceptionAfterThePaymentIsCreatedKeepsTheOrder(): void
    {
        $this->reply(201, $this->payment());
        $hook = static function (): void {
            throw new \RuntimeException('third party');
        };
        add_action('payplug_gateway_payment_created', $hook);

        try {
            $result = $this->create_link();
        } finally {
            remove_action('payplug_gateway_payment_created', $hook);
        }

        $this->assertSame([$result['order_id']], $this->kept_orders());
        $this->assertSame('pay_test_1', wc_get_order($result['order_id'])->get_transaction_id());
    }

    /**
     * @dataProvider failuresDeletingTheOrder
     */
    public function testOrderThatCannotBeDeletedIsLogged(bool $dto_fails, int $code): void
    {
        $this->assert_kept_order_is_logged('__return_false', $dto_fails, $code);
    }

    /**
     * WooCommerce can answer that the deletion worked while the order is still there.
     *
     * @dataProvider failuresDeletingTheOrder
     */
    public function testOrderStillThereAfterItsDeletionIsLogged(bool $dto_fails, int $code): void
    {
        $this->assert_kept_order_is_logged('__return_true', $dto_fails, $code);
    }

    private function assert_kept_order_is_logged(string $deletion, bool $dto_fails, int $code): void
    {
        add_filter('woocommerce_pre_delete_order', $deletion);

        try {
            [$result, $errors] = $this->failed_link($dto_fails);
        } finally {
            remove_filter('woocommerce_pre_delete_order', $deletion);
        }

        $this->assertSame([false, $code, null], [$result['result'], $result['code'], $result['order_id']]);
        $this->assertCount(1, $this->created);
        $this->assertSame($this->created, $this->kept_orders());
        $this->assertContains(sprintf('MCP: order #%d could not be deleted', $this->created[0]), $errors);
    }

    /**
     * @dataProvider failuresDeletingTheOrder
     */
    public function testDeletedOrderLogsNoDeletionError(bool $dto_fails, int $code): void
    {
        [$result, $errors] = $this->failed_link($dto_fails);

        $this->assertSame([false, $code, null], [$result['result'], $result['code'], $result['order_id']]);
        $this->assertCount(1, $this->created);
        $this->assertSame([], $this->kept_orders());
        $this->assertSame([], preg_grep('/could not be deleted/', $errors));
    }

    public function failuresDeletingTheOrder(): array
    {
        return [
            'payment refused by the API' => [false, 400],
            'payment request that cannot be built' => [true, 0],
        ];
    }

    private function set_api_key($api_key): void
    {
        update_option(self::SETTINGS, ['mode' => false, 'api_key' => $api_key]);
    }

    private function restore_option(string $name, $value): void
    {
        if (false === $value) {
            delete_option($name);
        } else {
            update_option($name, $value);
        }
    }

    private function payment(): string
    {
        return json_encode([
            'id' => 'pay_test_1', 'object' => 'payment', 'is_live' => false, 'is_paid' => false, 'is_refunded' => false,
            'is_3ds' => null, 'amount' => 2000, 'amount_refunded' => 0, 'created_at' => 1700000000, 'card' => null,
            'hosted_payment' => ['payment_url' => 'https://example.org/pay', 'paid_at' => null],
        ]);
    }

    private function reply(int $status, string $body): SdkHttpFake
    {
        return HttpClient::$REQUEST_HANDLER = new SdkHttpFake([self::PATH => [['status' => $status, 'body' => $body]]]);
    }

    private function create_link(array $customer = []): array
    {
        return (new Mcp())->createByLink(array_merge([
            'customer_id' => 0,
            'customer_address_email' => 'buyer@example.org',
            'customer_address_first_name' => 'Ada',
            'customer_address_last_name' => 'Buyer',
            'customer_address_address1' => '1 rue de Test',
            'customer_address_postcode' => '75001',
            'customer_address_city' => 'Paris',
            'customer_address_country' => 'FR',
            'customer_address_language' => 'fr',
        ], $customer), ['products' => [['product_id' => $this->product->get_id(), 'qty' => 1]]]);
    }

    /**
     * @return array the result of create_link() and the errors logged meanwhile
     */
    private function failed_link(bool $dto_fails): array
    {
        $this->reply(400, '{"message":"Refused"}');
        $throw = static function (): void {
            throw new \RuntimeException('third party');
        };
        if ($dto_fails) {
            add_filter('woocommerce_get_checkout_url', $throw);
        }
        $spy = GatewayLogSpy::start()->capture_wc_logger();
        $spy->gateway_logging_off();

        try {
            $result = $this->create_link();
        } finally {
            $spy->stop();
            remove_filter('woocommerce_get_checkout_url', $throw);
        }

        return [$result, array_column(array_filter($spy->entries, static fn ($entry) => 'error' === $entry['level']), 'message')];
    }

    private function kept_orders(): array
    {
        return array_values(array_filter($this->created, static fn ($id) => false !== wc_get_order($id)));
    }
}
