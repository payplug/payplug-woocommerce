<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugIpnResponse;
use Payplug\PayplugWoocommerce\Gateway\PayplugResponse;
use Payplug\PayplugWoocommerce\Model\Lock;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\FakePayment;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use PHPUnit\Framework\TestCase;

class PayplugPaymentLock_test extends TestCase
{
    private const PROCESSED = 'payplug_gateway_payment_response_processed';

    /** @var PayplugGateway */
    private $gateway;

    /** @var PayplugIpnResponse */
    private $ipn;

    /** @var \WC_Product_Simple */
    private $product;

    /** @var \WC_Order */
    private $order;

    /** @var string */
    private $payment_id;

    /** @var mixed */
    private $previous_manage_stock;

    /** @var callable[] callbacks added on PROCESSED */
    private $listeners = [];

    /** @var int */
    private $retrievals = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Lock::create_lock_table();
        $this->previous_manage_stock = get_option('woocommerce_manage_stock');
        update_option('woocommerce_manage_stock', 'yes');
        $this->product = new \WC_Product_Simple();
        $this->product->set_name('Beanie');
        $this->product->set_regular_price('10');
        $this->product->set_manage_stock(true);
        $this->product->set_stock_quantity(10);
        $this->product->save();

        $this->payment_id = uniqid('pay_');
        $this->order = $this->make_order();
        $this->gateway = new PayplugGateway();
        $this->gateway->response = new PayplugResponse($this->gateway);
        $this->ipn = new PayplugIpnResponse($this->gateway);
    }

    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            remove_action(self::PROCESSED, $listener);
        }
        remove_action('woocommerce_api_paypluggateway', [$this->ipn, 'handle_ipn_response']);
        Lock::delete_lock_by_payment_id($this->payment_id);
        $this->order->delete(true);
        $this->product->delete(true);
        update_option('woocommerce_manage_stock', $this->previous_manage_stock);
        parent::tearDown();
    }

    public function testSuccessNotificationAfterAFailedRetrievalCompletesTheOrder(): void
    {
        $this->api_answers([$this->outage()]);

        $this->validate_payment();
        $this->notify_success();

        $this->assert_paid_once();
    }

    public function testFailedRetrievalReleasesThePaymentWithoutARetryWhenNobodyWaits(): void
    {
        $this->api_answers([$this->outage()]);
        $spy = GatewayLogSpy::start();
        $started_at = microtime(true);

        try {
            $this->validate_payment();
        } finally {
            $spy->stop();
        }

        self::assertLessThan(0.9, microtime(true) - $started_at);
        self::assertSame(1, $this->retrievals);
        self::assertSame(0, $this->locks());
        self::assertSame(
            [sprintf('Order #%s : An error occurred while retrieving the payment data with the message : HTTP 503', $this->order->get_id())],
            array_column($spy->entries, 'message')
        );
    }

    public function testNotificationWaitingDuringAFailedRetrievalIsProcessed(): void
    {
        $this->api_answers([$this->notified_then($this->outage()), $this->paid()]);

        $this->validate_payment();

        self::assertSame(2, $this->retrievals);
        $this->assert_paid_once();
    }

    public function testRetryWaitsForAShortApiFaultToPass(): void
    {
        $failed_at = 0.0;
        $retried_at = 0.0;
        $this->api_answers([
            $this->notified_then(static function () use (&$failed_at): void {
                $failed_at = microtime(true);

                throw new \Exception('HTTP 503');
            }),
            function () use (&$retried_at) {
                $retried_at = microtime(true);

                return $this->paid();
            },
        ]);

        $this->validate_payment();

        self::assertGreaterThanOrEqual(0.9, $retried_at - $failed_at);
        $this->assert_paid_once();
    }

    public function testRetrievalIsRetriedOnlyOnceAndThePaymentStaysProcessable(): void
    {
        $this->api_answers([$this->notified_then($this->outage()), $this->notified_then($this->outage()), $this->paid()]);

        $this->validate_payment();

        self::assertSame(2, $this->retrievals);
        self::assertSame(0, $this->locks());
        self::assertSame('pending', $this->reload()->get_status());

        $this->notify_success();

        $this->assert_paid_once();
    }

    /**
     * @dataProvider entryPoints
     */
    public function testExceptionWhileProcessingPropagatesAndReleasesThePayment(string $entry_point): void
    {
        $this->api_answers([$this->paid()]);
        $this->when_processed(function (): void {
            $this->notify_success();

            throw new \RuntimeException('Third-party failure');
        });
        $thrown = null;

        try {
            $this->$entry_point();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown);
        self::assertSame('Third-party failure', $thrown->getMessage());
        self::assertSame(0, $this->locks());
    }

    /**
     * @dataProvider entryPoints
     */
    public function testPaymentIsProcessedOnceWhenARequestWaited(string $entry_point, int $retrievals): void
    {
        $this->api_answers([$this->paid(), $this->paid()]);
        $this->when_processed(function (): void {
            $this->notify_success();
            self::assertSame(2, $this->locks());
        });

        $this->$entry_point();

        self::assertSame($retrievals, $this->retrievals);
        $this->assert_paid_once();
    }

    public function entryPoints(): array
    {
        return [
            'return page' => ['validate_payment', 1],
            'notification' => ['notify_success', 0],
        ];
    }

    public function testRefusalIsProcessedOnceWhenARequestWaited(): void
    {
        $this->api_answers([$this->refused(), $this->refused()]);
        $this->when_processed(function (): void {
            $this->ipn->process_payment_resource($this->refused());
        });
        $processed = did_action(self::PROCESSED);

        $this->validate_payment();

        self::assertSame('failed', $this->reload()->get_status());
        self::assertSame($processed + 1, did_action(self::PROCESSED));
        self::assertSame(1, $this->retrievals);
        self::assertSame(0, $this->locks());
    }

    private function validate_payment(): void
    {
        $this->gateway->validate_payment($this->order->get_id(), true, true);
    }

    private function notify_success(): void
    {
        $this->ipn->process_payment_resource($this->paid());
    }

    private function assert_paid_once(): void
    {
        $order = $this->reload();
        $notes = preg_grep('/' . $this->payment_id . '/', array_column(wc_get_order_notes(['order_id' => $order->get_id()]), 'content'));
        self::assertTrue($order->is_paid());
        self::assertCount(1, $notes);
        self::assertSame(9, (int) wc_get_product($this->product->get_id())->get_stock_quantity());
        self::assertSame(0, $this->locks());
    }

    /**
     * Script the API: each retrieval takes the next answer, and runs it when it is a closure.
     *
     * @param array $answers
     */
    private function api_answers(array $answers): void
    {
        $this->gateway->payplug_api = new class (function () use (&$answers) {
            $this->retrievals++;
            $answer = array_shift($answers);

            return $answer instanceof \Closure ? $answer() : $answer;
        }) {
            private $answer;

            public function __construct(\Closure $answer)
            {
                $this->answer = $answer;
            }

            public function payment_retrieve($id)
            {
                return ($this->answer)();
            }
        };
    }

    private function outage(): \Closure
    {
        return static function (): void {
            throw new \Exception('HTTP 503');
        };
    }

    private function notified_then(\Closure $answer): \Closure
    {
        return function () use ($answer) {
            $this->notify_success();
            self::assertFalse($this->reload()->is_paid());

            return $answer();
        };
    }

    private function when_processed(callable $listener): void
    {
        $this->listeners[] = $listener;
        add_action(self::PROCESSED, $listener);
    }

    private function paid(): FakePayment
    {
        $payment = new FakePayment($this->payment_id, $this->order->get_id());
        $payment->payment_method = null;
        $payment->is_paid = true;

        return $payment;
    }

    private function refused(): FakePayment
    {
        $payment = new FakePayment($this->payment_id, $this->order->get_id());
        $payment->payment_method = null;
        $payment->failure = (object) ['message' => 'refused'];

        return $payment;
    }

    private function make_order(): \WC_Order
    {
        $order = wc_create_order();
        $order->add_product($this->product, 1);
        $order->set_payment_method('payplug');
        $order->set_transaction_id($this->payment_id);
        $order->calculate_totals();
        $order->save();

        return $order;
    }

    private function reload(): \WC_Order
    {
        return wc_get_order($this->order->get_id());
    }

    private function locks(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->base_prefix}woocommerce_payplug_lock WHERE payment_id = %s", $this->payment_id));
    }
}
