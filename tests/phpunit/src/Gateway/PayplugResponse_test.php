<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugResponse;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\FakePayment;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\GatewayLogSpy;
use Payplug\PayplugWoocommerce\Upc\PaymentCaptureOutcomeApplier;
use PayplugUnifiedCore\Output\PaymentOutput;
use PHPUnit\Framework\TestCase;

class PayplugResponse_test extends TestCase
{
    /** @var \WC_Order[] */
    private $orders = [];

    /** @var \WC_Product_Simple */
    private $product;

    /** @var PayplugResponse */
    private $response;

    /** @var callable|null */
    private $item_loader;

    /** @var mixed */
    private $previous_manage_stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous_manage_stock = get_option('woocommerce_manage_stock');
        update_option('woocommerce_manage_stock', 'yes');
        $this->product = new \WC_Product_Simple();
        $this->product->set_name('Beanie');
        $this->product->set_regular_price('10');
        $this->product->set_manage_stock(true);
        $this->product->set_stock_quantity(10);
        $this->product->save();
        // Built before any GatewayLogSpy::start(): the gateway constructor resets the logging flag.
        $this->response = new PayplugResponse(new PayplugGateway());
    }

    protected function tearDown(): void
    {
        if (null !== $this->item_loader) {
            remove_action('woocommerce_order_status_failed', $this->item_loader, 5);
        }
        foreach ($this->orders as $order) {
            $order->delete(true);
        }
        $this->product->delete(true);
        update_option('woocommerce_manage_stock', $this->previous_manage_stock);
        parent::tearDown();
    }

    public function testNotificationForADeletedOrderIsLoggedWithoutAFatal(): void
    {
        $spy = GatewayLogSpy::start();

        try {
            $this->notify($this->failure('pay_1', 987654321));
        } finally {
            $spy->stop();
        }

        self::assertSame([['level' => 'error', 'message' => 'Coudn\'t find order #987654321 (Transaction pay_1).', 'context' => ['source' => 'payplug_gateway']]], $spy->entries);
    }

    public function testFailureOfTheCurrentAttemptFailsTheOrder(): void
    {
        $order = $this->make_order('payplug', 'pay_1');
        $fired = did_action('payplug_gateway_payment_response_processed');

        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame('failed', $this->status($order));
        self::assertSame('pay_1', $this->reload($order)->get_meta('_payplug_metadata')['transaction_id']);
        self::assertSame($fired + 1, did_action('payplug_gateway_payment_response_processed'));
    }

    /**
     * @dataProvider staleFailures
     */
    public function testStaleFailureLeavesTheOrderUntouched(string $method, string $current, string $notified): void
    {
        $order = $this->make_order($method, $current, 'on-hold');
        $order->update_meta_data('_payplug_metadata', ['transaction_id' => 'current']);
        $order->save();
        $notes = count(wc_get_order_notes(['order_id' => $order->get_id()]));
        $fired = did_action('payplug_gateway_payment_response_processed');
        $spy = GatewayLogSpy::start();

        try {
            $this->notify($this->failure($notified, $order->get_id()));
        } finally {
            $spy->stop();
        }

        self::assertSame('on-hold', $this->status($order));
        self::assertSame(9, $this->stock());
        self::assertSame(['transaction_id' => 'current'], $this->reload($order)->get_meta('_payplug_metadata'));
        self::assertCount($notes, wc_get_order_notes(['order_id' => $order->get_id()]));
        self::assertSame($fired, did_action('payplug_gateway_payment_response_processed'));
        self::assertSame(
            [sprintf('Order #%s : failed transaction %s ignored (payment method %s, current transaction %s).', $order->get_id(), $notified, $method, $current)],
            array_column($spy->entries, 'message')
        );
    }

    public function staleFailures(): array
    {
        return [
            'repaid by bank transfer' => ['bacs', 'pay_1', 'pay_1'],
            'replaced by Apple Pay' => ['apple_pay', 'pay_2', 'pay_1'],
            'no transaction on the order' => ['payplug', '', 'pay_1'],
            'no payment method' => ['', 'pay_1', 'pay_1'],
        ];
    }

    /**
     * @dataProvider retailMethods
     */
    public function testRetailFailureAfterAHostedFieldsAttemptIsApplied(string $method): void
    {
        $order = $this->make_order($method, 'pay_2');
        $order->update_meta_data('_payplug_upc_operation_id', 'op_1');
        $order->save();

        $this->notify($this->failure('pay_2', $order->get_id()));

        self::assertSame('failed', $this->status($order));
    }

    public function retailMethods(): array
    {
        return ['Bancontact' => ['bancontact'], 'card mode switched to Retail' => ['payplug']];
    }

    public function testAbandonedRetailFailureIsIgnoredWhileAHostedFieldsPaymentIsPending(): void
    {
        $order = $this->make_order('payplug', 'pay_1');
        (new PaymentCaptureOutcomeApplier())->apply($order, new PaymentOutput(200, '{"id":"op_1","execCode":"0001"}', 'https://bank.example.test/challenge', null, null));

        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame('pending', $this->status($order));
    }

    public function testSuccessIsNeverIgnored(): void
    {
        $order = $this->make_order('bacs', 'pay_2', 'on-hold');
        $payment = new FakePayment('pay_1', $order->get_id());
        $payment->payment_method = null;
        $payment->is_paid = true;

        $this->notify($payment);

        self::assertTrue($this->reload($order)->is_paid());
        self::assertSame('pay_1', $this->reload($order)->get_transaction_id());
    }

    public function testDeclineThatNeverReducedStockLeavesItUnchanged(): void
    {
        $order = $this->make_order('payplug', 'pay_1');

        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
    }

    public function testRefusedOneyRestoresStockOnceEvenWhenReplayed(): void
    {
        $order = $this->make_order('oney_x3_with_fees', 'pay_1');
        $this->notify($this->pending_oney('pay_1', $order->get_id()));
        self::assertSame(9, $this->stock());

        $this->notify($this->failure('pay_1', $order->get_id()));
        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
    }

    public function testRefusedOneyLeftPendingByAnOlderVersionRestoresStock(): void
    {
        $order = $this->make_order('oney_x3_with_fees', 'pay_1');
        // Older versions reduced the items without flagging the order.
        wc_reduce_stock_levels($order->get_id());
        self::assertSame(9, $this->stock());

        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
    }

    public function testStockHeldByAPendingOneyIsReleasedWhenTheRepaidOrderIsCancelled(): void
    {
        $order = $this->make_order('oney_x3_with_fees', 'pay_1');
        $this->notify($this->pending_oney('pay_1', $order->get_id()));
        $order = $this->reload($order);
        $order->set_payment_method('paypal');
        $order->save();
        $this->notify($this->failure('pay_1', $order->get_id()));
        self::assertSame(9, $this->stock());

        $this->reload($order)->update_status('cancelled');

        self::assertSame(10, $this->stock());
    }

    public function testPendingOneyDoesNotTakeStockBackOnACancelledOrder(): void
    {
        $order = $this->make_order('oney_x3_with_fees', 'pay_1');
        $this->notify($this->pending_oney('pay_1', $order->get_id()));
        $this->reload($order)->update_status('cancelled');
        self::assertSame(10, $this->stock());

        $this->notify($this->pending_oney('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
    }

    public function testPendingOneyThenPaidReducesStockOnce(): void
    {
        $order = $this->make_order('oney_x3_with_fees', 'pay_1');
        $this->notify($this->pending_oney('pay_1', $order->get_id()));
        $this->notify($this->pending_oney('pay_1', $order->get_id()));

        $this->reload($order)->payment_complete('pay_1');

        self::assertSame(9, $this->stock());
    }

    public function testFailureOfAReducedOrderRestoresStockAndLetsALaterPaymentReduceItAgain(): void
    {
        $order = $this->make_order('payplug', 'pay_1', 'on-hold');

        $this->notify($this->failure('pay_1', $order->get_id()));
        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
        self::assertFalse((bool) $order->get_data_store()->get_stock_reduced($order->get_id()));

        $this->reload($order)->payment_complete('pay_2');
        self::assertSame(9, $this->stock());
    }

    public function testStockIsNotRestoredTwiceWhenItemsWereLoadedBeforeTheCoreRestore(): void
    {
        $order = $this->make_order('payplug', 'pay_1', 'on-hold');
        $this->item_loader = static function ($id, $failed_order): void {
            $failed_order->get_items();
        };
        add_action('woocommerce_order_status_failed', $this->item_loader, 5, 2);

        $this->notify($this->failure('pay_1', $order->get_id()));

        self::assertSame(10, $this->stock());
    }

    private function make_order(string $method, string $transaction_id, string $status = 'pending'): \WC_Order
    {
        $order = wc_create_order();
        $order->add_product($this->product, 1);
        $order->set_payment_method($method);
        $order->set_transaction_id($transaction_id);
        $order->calculate_totals();
        $order->save();
        if ('pending' !== $status) {
            $order->update_status($status);
        }
        $this->orders[] = $order;

        return $this->reload($order);
    }

    private function failure(string $id, int $order_id): FakePayment
    {
        $payment = new FakePayment($id, $order_id);
        $payment->payment_method = null;
        $payment->failure = (object) ['message' => 'refused'];

        return $payment;
    }

    private function pending_oney(string $id, int $order_id): FakePayment
    {
        $payment = new FakePayment($id, $order_id);
        $payment->payment_method = ['type' => 'oney_x3_with_fees', 'is_pending' => true];

        return $payment;
    }

    private function notify(FakePayment $payment): void
    {
        $this->response->process_payment($payment, false, 'ipn');
    }

    private function stock(): int
    {
        return (int) wc_get_product($this->product->get_id())->get_stock_quantity();
    }

    private function status(\WC_Order $order): string
    {
        return $this->reload($order)->get_status();
    }

    private function reload(\WC_Order $order): \WC_Order
    {
        return wc_get_order($order->get_id());
    }
}
