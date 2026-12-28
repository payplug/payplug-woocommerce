<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugResponse;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\FakePayment;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\PayplugWoocommerceRequestDouble;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\WooCommerceAjaxFixtures;
use Payplug\Resource\Payment;
use PHPUnit\Framework\TestCase;

class PayplugGatewayProcessPayment_test extends TestCase
{
    use WooCommerceAjaxFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->set_up_wc_frontend();
    }

    protected function tearDown(): void
    {
        $this->tear_down_wc_frontend();
        parent::tearDown();
    }

    /**
     * The Store API (Blocks checkout) never sets order_awaiting_payment: it keeps the order in
     * store_api_draft_order. A guest paying through Blocks must still own the order afterwards.
     */
    public function test_process_payment_of_a_guest_store_api_order_leaves_it_owned_by_the_session(): void
    {
        $order = $this->make_order(['payment_method' => 'payplug']);
        WC()->session->set('store_api_draft_order', $order->get_id());
        self::assertSame(0, $this->session_order_id());

        $this->make_gateway()->process_payment($order->get_id());

        self::assertSame($order->get_id(), $this->session_order_id());
    }

    public function test_check_payment_accepts_a_guest_store_api_order_after_process_payment(): void
    {
        $order = $this->make_order(['payment_method' => 'payplug', 'transaction_id' => true]);
        WC()->session->set('store_api_draft_order', $order->get_id());
        $this->make_gateway()->process_payment($order->get_id());

        $request = new PayplugWoocommerceRequestDouble();
        $request->payment = new FakePayment($order->get_transaction_id(), $order->get_id());
        $request->payment->is_paid = true;
        $request->payment->paid_at = 1700000000;
        $_POST = ['payment_id' => $order->get_transaction_id()];

        $response = $this->capture_ajax([$request, 'check_payment']);

        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['success']);
    }

    public function test_process_payment_of_an_unknown_order_does_not_touch_the_session(): void
    {
        try {
            $this->make_gateway()->process_payment(987654321);
            self::fail('An unknown order must throw.');
        } catch (\Exception $e) {
            self::assertSame(0, $this->session_order_id());
        }
    }

    /**
     * @dataProvider methods_before_the_saved_card
     */
    public function test_a_declined_saved_card_fails_the_order(string $method, string $title, string $expected_title): void
    {
        $customer_id = $this->make_customer();
        $order = $this->make_order(['payment_method' => $method, 'customer_id' => $customer_id]);
        $order->set_currency('EUR');
        $order->set_payment_method_title($title);
        $order->save();
        $token = $this->make_token($customer_id);
        $gateway = $this->make_gateway();
        $gateway->method_title = 'PayPlug';
        $gateway->payplug_api = $this->declining_api();
        $gateway->response = new PayplugResponse($gateway);
        $_POST['wc-payplug-payment-token'] = (string) $token->get_id();

        try {
            $gateway->process_payment($order->get_id());
        } finally {
            $token->delete(true);
        }

        $order = wc_get_order($order->get_id());
        self::assertSame('failed', $order->get_status());
        self::assertSame('payplug', $order->get_payment_method());
        self::assertSame($expected_title, $order->get_payment_method_title());
        self::assertSame('pay_declined', $order->get_transaction_id());
    }

    public function methods_before_the_saved_card(): array
    {
        return [
            'no method' => ['', '', 'PayPlug'],
            'bank transfer' => ['bacs', 'Virement bancaire', 'PayPlug'],
            'card, title set by the merchant' => ['payplug', 'Carte bancaire', 'Carte bancaire'],
        ];
    }

    private function make_token(int $customer_id): \WC_Payment_Token_CC
    {
        $token = new \WC_Payment_Token_CC();
        $token->set_token('card_test');
        $token->set_gateway_id('payplug');
        $token->set_card_type('visa');
        $token->set_last4('4242');
        $token->set_expiry_month('12');
        $token->set_expiry_year('2099');
        $token->set_user_id($customer_id);
        $token->save();

        return $token;
    }

    private function declining_api(): object
    {
        return new class () {
            public function payment_create(array $data): Payment
            {
                return Payment::fromAttributes([
                    'id' => 'pay_declined',
                    'is_paid' => false,
                    'is_refunded' => false,
                    'is_3ds' => false,
                    'is_live' => false,
                    'amount' => $data['amount'],
                    'amount_refunded' => 0,
                    'created_at' => 1700000000,
                    'metadata' => $data['metadata'],
                    'hosted_payment' => null,
                    'failure' => ['code' => 'card_declined', 'message' => 'The card was declined.'],
                ]);
            }
        };
    }

    private function make_gateway(): PayplugGateway
    {
        return new class () extends PayplugGateway {
            public function process_standard_payment($order, $amount, $customer_id)
            {
                return ['result' => 'success'];
            }

            public function validate_order_amount($amount, ?string $currency = null)
            {
                return $amount;
            }
        };
    }
}
