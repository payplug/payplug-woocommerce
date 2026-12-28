<?php

namespace Payplug\PayplugWoocommerce\Gateway;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Utilities\OrderUtil;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;
use Payplug\Resource\IVerifiableAPIResource;
use Payplug\Resource\Payment as PaymentResource;
use Payplug\Resource\Refund as RefundResource;
use PayplugUnifiedCore\Utilities\Helpers\AmountHelper;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

/**
 * Process responses from PayPlug.
 */
class PayplugResponse
{
    private $gateway;

    public function __construct(PayplugGateway $gateway)
    {
        $this->gateway = $gateway;
    }

    /**
     * Process payment.
     *
     * @param $resource
     * @param $is_payment_with_token
     *
     * @throws \WC_Data_Exception
     *
     * @return void
     */
    public function process_payment($resource, $is_payment_with_token = false, $source = ''): void
    {
        $order_id = wc_clean($resource->metadata['order_id']);

        $order = wc_get_order($order_id);

        // Ignore undefined orders
        if (!$order) {
            PayplugGateway::log(sprintf('Coudn\'t find order #%s (Transaction %s).', $order_id, wc_clean($resource->id)), 'error');

            return;
        }

        $gateway_id = $order->get_payment_method();
        $metadata = PayplugWoocommerceHelper::extract_transaction_metadata($resource);

        /**
         * Checking if it is coming from the order confirmation page or the IPN
         */
        if (($gateway_id == $this->gateway->id) || (!empty($source) && ($source === 'ipn'))) {
            // Ignore cancelled orders
            if ($order->has_status('refunded')) {
                PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' order has been refunded. Ignoring IPN', $order_id));

                return;
            }
            $paid_date = $order->get_date_paid();
            if (isset($paid_date) && !$order->is_paid()) {
                $finished_status = wc_get_is_paid_statuses();
                $order->set_status($finished_status[0]);
            }

            // Ignore paid orders
            if ($order->is_paid()) {
                PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' order is already complete. Ignoring IPN. "' . !empty($source) ? '[IPN]' : '' . '"', $order_id));

                return;
            }

            // Handle failed payments
            if (!empty($resource->failure)) {
                $this->process_failure($order, $order_id, $resource, (string) $source, $metadata);

                return;
            } elseif (($resource->failure == null) && !empty($resource->payment_method['is_pending'])
                && ($resource->payment_method['is_pending'] == true)) {
                $this->handle_pending_oney($order, $resource, $source);
            }

            // Save Logs of the payment for the different payment gateways:
            // For Oney 4 gateways & Bancontact gateway: "$resource->payment_method" exists and is an array
            // but not for Payplug credit card gateway (in this case we check the payment_method from the order itself not the $resource)
            if (isset($resource->payment_method) && is_array($resource->payment_method)) {
                $gateway_id = $resource->payment_method['type'];

                switch ($gateway_id) {
                    case 'oney_' === substr($gateway_id, 0, 5):
                        $this->oney_ipn($resource);
                        break;
                    case 'bancontact':
                        $this->bancontact_ipn($resource, $source);
                        break;
                    case 'apple_pay':
                        $this->apple_pay_ipn($resource, $source);
                        break;
                    case 'american_express':
                        $this->amex_ipn($resource, $source);
                        break;
                }
            } elseif ('payplug' == $gateway_id) {
                if (!$is_payment_with_token) {
                    $this->payplug_ipn($resource, $source);
                }
            }

            // Handle successful payments
            if ($resource->is_paid) {
                if (!$is_payment_with_token) {
                    $this->maybe_save_card($resource);
                }
                $this->maybe_save_address_hash($resource);
                $order->add_order_note(sprintf(__('PayPlug %s OK | Transaction %s', 'payplug'), strtoupper($source), wc_clean($resource->id)));
                $order->payment_complete(wc_clean($resource->id));
                if (PayplugWoocommerceHelper::is_pre_30()) {
                    $order->reduce_order_stock();
                }
                /**
                 * Fires once a payment response has been processed.
                 *
                 * @param int $order_id Order ID
                 * @param PaymentResource $resource Payment resource
                 */
                \do_action('payplug_gateway_payment_response_processed', $order_id, $resource);
                PayplugWoocommerceHelper::set_flag_ipn_order($order, $metadata, false);
                PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' payment %s %s processing completed successfully.', strtoupper($source), $order_id, $resource->id));
            }
        }
    }

    /**
     * Apply a failed payment to the order, unless the order has moved on to another attempt.
     *
     * @param int|string $order_id
     * @param PaymentResource $resource
     */
    private function process_failure(\WC_Order $order, $order_id, $resource, string $source, array $metadata): void
    {
        $gateway_id = $order->get_payment_method();

        if (!$this->is_current_attempt($order, $resource)) {
            PayplugGateway::log(sprintf('Order #%s : failed transaction %s ignored (payment method %s, current transaction %s).', $order_id, wc_clean($resource->id), $gateway_id, $order->get_transaction_id()));

            return;
        }

        if ($order->get_status() != 'failed') {
            $order->update_status('failed', sprintf(__('PayPlug %s OK | Transaction %s failed : %s', 'payplug'), strtoupper($source), $resource->id, wc_clean($resource->failure->message)));
        }

        /** This action is documented in src/Gateway/PayplugResponse */
        \do_action('payplug_gateway_payment_response_processed', $order_id, $resource);
        PayplugWoocommerceHelper::set_flag_ipn_order($order, $metadata, false);
        PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' payment IPN %s processing completed but failed.', $order_id, $resource->id));
        $this->restore_stock($order->get_id());
    }

    /**
     * Whether the order is still settled by this module and by this very transaction.
     *
     * @param PaymentResource $resource
     */
    private function is_current_attempt(\WC_Order $order, $resource): bool
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway_id = $order->get_payment_method();

        return isset($gateways[$gateway_id])
            && $gateways[$gateway_id] instanceof PayplugGateway
            && (string) $order->get_transaction_id() === (string) $resource->id;
    }

    /**
     * Give the order's stock back exactly once. The first call covers orders flagged as reduced and
     * resets the flag; the second covers Oney orders left pending without it by older versions. Both take
     * the id so the items are read fresh: WooCommerce 11 may already have restored them.
     */
    private function restore_stock(int $order_id): void
    {
        wc_maybe_increase_stock_levels($order_id);
        wc_increase_stock_levels($order_id);
    }

    /**
     * Handle pending oney payments orders
     *
     * @param $order
     * @param $resource
     *
     * @return void
     */
    public function handle_pending_oney($order, $resource, $source): void
    {
        $order->add_order_note(sprintf(__('PayPlug %s OK | Transaction %s | Payment PENDING to be checked by an Oney agent', 'payplug'), strtoupper($source), wc_clean($resource->id)));
        // Not wc_reduce_stock_levels(): it does not flag the order, so WooCommerce would never give
        // the stock back when the order is cancelled.
        if (!$order->has_status('cancelled')) {
            wc_maybe_reduce_stock_levels($order->get_id());
        }
    }

    /**
     * Payplug IPN
     *
     * @param $resource
     */
    public function payplug_ipn($resource, $source): void
    {
        $order_id = wc_clean($resource->metadata['order_id']);
        PayplugGateway::log(sprintf('Order #%s : Begin processing Payplug payment %s %s', $order_id, strtoupper($source), $resource->id));
    }

    /**
     * Bancontact IPN
     *
     * @param $resource
     */
    public function bancontact_ipn($resource, $source): void
    {
        $order_id = wc_clean($resource->metadata['order_id']);
        PayplugGateway::log(sprintf('Order #%s : Begin processing Bancontact payment %s %s', $order_id, strtoupper($source), $resource->id));
    }

    /**
     * Apple Pay IPN
     *
     * @param $resource
     */
    public function apple_pay_ipn($resource, $source): void
    {
        $order_id = wc_clean($resource->metadata['order_id']);
        PayplugGateway::log(sprintf('Order #%s : Begin processing Apple Pay payment %s %s', $order_id, strtoupper($source), $resource->id));
    }

    /**
     * American Express IPN
     *
     * @param $resource
     */
    public function amex_ipn($resource, $source): void
    {
        $order_id = wc_clean($resource->metadata['order_id']);
        PayplugGateway::log(sprintf('Order #%s : Begin processing Amex payment %s %s', $order_id, strtoupper($source), $resource->id));
    }

    /**
     * Oney IPN
     *
     * @param $resource
     */
    public function oney_ipn($resource): void
    {
        $gateway_id = $resource->payment_method['type'];
        $order_id = wc_clean($resource->metadata['order_id']);

        if (($resource->is_paid == true) && ($resource->failure == null)) {
            PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' payment SUCCESS', $order_id));
        }

        if (($resource->is_paid == false) && ($resource->failure != null)) {
            PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' payment FAILED', $order_id));
        }

        if (($resource->is_paid == false) && ($resource->failure == null) && ($resource->payment_method['is_pending'] == true)) {
            PayplugGateway::log(sprintf('Order #%s : ' . $this->gateway_name($gateway_id) . ' payment PENDING and checked by an Oney agent', $order_id));
        }
    }

    /**
     * Get the gateway name from the gateway_id
     *
     * @param $gateway_id
     */
    private function gateway_name($gateway_id)
    {
        return ucwords(str_replace('_', ' ', $gateway_id));
    }

    /**
     * Process refund.
     *
     * @param $resource
     * @param bool $ignore_woocommerce_refund Flag to determine if IPN notification for refunds created by WooCommerce
     *                                        should be ignored or not. Default to true.
     *
     * @throws \Exception
     */
    public function process_refund($resource, $ignore_woocommerce_refund = true): void
    {
        $refund_id = wc_clean($resource->id);
        $transaction_id = wc_clean($resource->payment_id);
        $order = $this->get_order_from_transaction_id($transaction_id);
        if (!$order) {
            PayplugGateway::log(sprintf('Coudn\'t find order for transaction %s (Refund %s).', wc_clean($resource->payment_id), wc_clean($resource->id)), 'error');

            return;
        }
        $order_id = PayplugWoocommerceHelper::is_pre_30() ? $order->id : $order->get_id();

        PayplugGateway::log(sprintf('Order #%s : Begin processing refund IPN %s', $order_id, $resource->id));

        $refund_exist = $this->refund_exist_for_order($order_id, $refund_id);
        if ($refund_exist) {
            PayplugGateway::log(sprintf('Order #%s : Refund has already been processed. Ignoring IPN.', $order_id));

            return;
        }

        // Since refund notification doesn't contain the full resource, we need to retrieve
        // the refund resource to access its metadata.
        try {
            $refund = $this->gateway->payplug_api->refund_retrieve($transaction_id, $refund_id);
        } catch (\Exception $e) {
            PayplugGateway::log(sprintf('Order #%s : Fail to retrieve refund data with error %s', $order_id, $e->getMessage()));

            return;
        }

        if (
            $ignore_woocommerce_refund
            && isset($refund->metadata['refund_from'])
            && 'woocommerce' === $refund->metadata['refund_from']
        ) {
            PayplugGateway::log(sprintf('Order #%s : Refund created by WooCommerce. Ignoring IPN.', $order_id));

            return;
        }

        $refund = wc_create_refund([
            'amount' => AmountHelper::fromCents((int) $resource->amount, $order->get_currency()),
            'reason' => isset($resource->metadata['reason']) ? $resource->metadata['reason'] : null,
            'order_id' => (int) $order_id,
            'refund_id' => 0,
            'refund_payment' => false,
        ]);
        if (is_wp_error($refund)) {
            PayplugGateway::log($refund->get_error_message());
        }

        $refund_meta_key = sprintf('_pr_%s', wc_clean($resource->id));
        if (PayplugWoocommerceHelper::is_pre_30()) {
            update_post_meta($order_id, $refund_meta_key, $resource->id);
        } else {
            $order->add_meta_data($refund_meta_key, $resource->id, true);
            $order->save();
        }

        $note = sprintf(__('Refund %s : Refunded %s', 'payplug'), wc_clean($resource->id), wc_price(AmountHelper::fromCents((int) $resource->amount, $order->get_currency()), ['currency' => $order->get_currency()]));
        if (!empty($resource->metadata['reason'])) {
            $note .= sprintf(' (%s)', esc_html($resource->metadata['reason']));
        }
        $order->add_order_note($note);

        /**
         * Fires once a refund response has been processed.
         *
         * @param int $order_id Order ID
         * @param RefundResource $resource Refund resource
         */
        \do_action('payplug_gateway_refund_response_processed', $order_id, $resource);

        try {
            $payment = $this->gateway->payplug_api->payment_retrieve($transaction_id);
            $metadata = PayplugWoocommerceHelper::extract_transaction_metadata($payment);
            PayplugWoocommerceHelper::save_transaction_metadata($order, $metadata);
        } catch (\Exception $e) {
        }

        PayplugGateway::log(sprintf('Order #%s : Refund IPN %s processing completed.', $order_id, $resource->id));
    }

    /**
     * Get an order from its transaction id.
     *
     * @param int $transaction_id
     *
     * @return bool|\WC_Order
     */
    protected function get_order_from_transaction_id($transaction_id)
    {
        global $wpdb;

        if (OrderUtil::custom_orders_table_usage_is_enabled()) {
            $orders = wc_get_orders(
                [
                    'field_query' => [
                        [
                            'field' => 'transaction_id',
                            'value' => $transaction_id,
                        ],
                    ],
                ]
            );
            $order = $orders[0];
            $order_id = $order->get_id();
        //$sql = "SELECT o.id FROM $wpdb->wc_orders o WHERE o.transaction_id = %s";
        } else {
            $order_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_transaction_id' AND meta_value = %s",
                    $transaction_id
                )
            );
        }

        return !is_null($order_id) ? wc_get_order($order_id) : false;
    }

    /**
     * Check if a refund id already exist for the order.
     *
     * @param string $refund_id
     *
     * @return bool
     */
    protected function refund_exist_for_order($order_id, $refund_id)
    {
        global $wpdb;

        if (OrderUtil::custom_orders_table_usage_is_enabled()) {
            $results = wc_get_orders(
                [
                    'meta_query' => [
                        [
                            'field_query' => [
                                'relation' => 'AND',
                                [
                                    'field' => 'meta_key',
                                    'value' => '_pr_' . esc_sql($refund_id),
                                ],
                                [
                                    'field' => 'meta_value',
                                    'value' => $refund_id,
                                ],
                                [
                                    'field' => 'order_id',
                                    'value' => (int) $order_id,
                                ],
                            ],
                        ],
                    ],
                ]
            );
        } else {
            $sql = "
			SELECT p.ID
				FROM $wpdb->posts p
				INNER JOIN $wpdb->postmeta pm
					ON p.ID = pm.post_id
				WHERE 1=1
				AND p.post_type = %s
				AND p.ID = %d
				AND pm.meta_key LIKE '_pr_" . esc_sql($refund_id) . "'
				AND pm.meta_value = %s
			LIMIT 1
			";

            $results = $wpdb->get_col(
                $wpdb->prepare(
                    $sql,
                    'shop_order',
                    (int) $order_id,
                    $refund_id
                )
            );
        }

        return !empty($results) ? true : false;
    }

    /**
     * Save card from the transaction.
     *
     * @param IVerifiableAPIResource $resource
     *
     * @return bool
     */
    protected function maybe_save_card($resource)
    {
        if (!isset($resource->card) || empty($resource->card->id)) {
            return false;
        }

        if (!isset($resource->metadata['customer_id'])) {
            return false;
        }

        $customer = get_user_by('id', $resource->metadata['customer_id']);
        if (!$customer || 0 === (int) $customer->ID) {
            return false;
        }

        $merchant_id = $this->gateway->get_merchant_id();
        if (empty($merchant_id)) {
            return false;
        }

        PayplugGateway::log(sprintf('Saving card from transaction %s for customer %s', wc_clean($resource->id), $customer->ID));

        $token = new WC_Payment_Token_CC();
        $existing_tokens = WC_Payment_Tokens::get_customer_tokens($customer->ID, $this->gateway->id);
        $set_token = wc_clean($resource->card->id);
        $set_last4 = wc_clean($resource->card->last4);
        $set_expiry_year = wc_clean($resource->card->exp_year);
        $set_expiry_month = zeroise((int) wc_clean($resource->card->exp_month), 2);
        $set_card_type = \strtolower(wc_clean($resource->card->brand));
        if (!empty($existing_tokens)) {
            foreach ($existing_tokens as $token_id => $existing_token) {
                $current_data = $existing_token->get_data();
                if ($current_data['token'] === $set_token &&
                    $current_data['last4'] === $set_last4 &&
                    $current_data['expiry_year'] === $set_expiry_year &&
                    $current_data['expiry_month'] === $set_expiry_month &&
                    $current_data['card_type'] === $set_card_type) {
                    $token->set_id($current_data['id']);
                }
            }
        }

        $token->set_token($set_token);
        $token->set_gateway_id('payplug');
        $token->set_last4($set_last4);
        $token->set_expiry_year($set_expiry_year);
        $token->set_expiry_month($set_expiry_month);
        $token->set_card_type($set_card_type);
        $token->set_user_id($customer->ID);
        $token->add_meta_data('mode', $resource->is_live ? 'live' : 'test', true);
        $token->add_meta_data('payplug_account', \wc_clean($merchant_id), true);
        $token->save();

        PayplugGateway::log(sprintf('Payment card saved', wc_clean($resource->id), $customer->ID));

        return true;
    }

    /**
     * Save shipping address.
     *
     * @param IVerifiableAPIResource $resource
     *
     * @return bool
     */
    protected function maybe_save_address_hash($resource)
    {
        if (!isset($resource->metadata['customer_id'])) {
            return false;
        }

        $customer = get_user_by('id', $resource->metadata['customer_id']);
        if (!$customer || 0 === (int) $customer->ID) {
            return false;
        }

        $shipping = [];
        foreach (PayplugAddressData::$address_fields as $field) {
            $shipping[$field] = $resource->shipping->{$field};
        }

        $shipping_hash = PayplugAddressData::hash_address($shipping);
        $hash_list = PayplugAddressData::get_customer_addresses_hash($customer->ID);
        $hash_list[] = $shipping_hash;
        $hash_list = array_unique($hash_list);
        PayplugAddressData::update_customer_addresses_hash($customer->ID, $hash_list);

        return true;
    }
}
