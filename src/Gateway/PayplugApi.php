<?php

namespace Payplug\PayplugWoocommerce\Gateway;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

use Payplug\Core\HttpClient;
use Payplug\Exception\ConfigurationException;
use Payplug\Exception\NotFoundException;
use Payplug\Exception\UnauthorizedException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;
use Payplug\PayplugWoocommerce\Traits\ServiceGetter;

/**
 * Handle calls to PayPlug PHP client.
 */
class PayplugApi
{
    use ServiceGetter;

    /**
     * @var PayplugGateway
     */
    protected $gateway;

    private $api_payplug;

    /**
     * @var string
     */
    private $bearer_token = '';

    /**
     * PayplugApi constructor.
     *
     * @param PayplugGateway $gateway
     */
    public function __construct($gateway)
    {
        $this->gateway = $gateway;
    }

    /**
     * Get register url
     *
     * @param string $setup_redirection_uri
     * @param string|null $oauth_callback_uri defaults to $setup_redirection_uri
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return object
     */
    public function retrieve_register_url($setup_redirection_uri, $oauth_callback_uri = null)
    {
        $oauth_callback_uri = $oauth_callback_uri ?? $setup_redirection_uri;

        return $this->do_request_with_fallback('\Payplug\Authentication::getRegisterUrl', [$setup_redirection_uri, $oauth_callback_uri]);
    }

    /**
     * Configure PayPlug client.
     */
    public function init(): void
    {
        $current_mode = PayplugWoocommerceHelper::check_mode() ? 'live' : 'test';
        $bearer_token = $this->get_api()->get_bearer_token($current_mode);
        $this->bearer_token = (string) $bearer_token;
        try {
            $this->api_payplug = Payplug::init([
                'secretKey' => (string) $bearer_token,
                'apiVersion' => '2019-08-06',
            ]);
            HttpClient::setDefaultUserAgentProduct(
                'PayPlug-WooCommerce',
                PAYPLUG_GATEWAY_VERSION,
                sprintf('WooCommerce/%s', WC()->version)
            );
        } catch (ConfigurationException $e) {
            $new_token = $this->get_api()->renew_jwt($current_mode);
            $this->bearer_token = (string) $new_token;
            if (empty($new_token)) {
                if ('' === $new_token) {
                    wc_get_logger()->error(
                        sprintf('No PayPlug token for the %s mode, logging the merchant out: %s', $current_mode, $e->getMessage()),
                        ['source' => 'payplug_gateway']
                    );
                    PayplugWoocommerceHelper::payplug_logout();
                }

                return;
            }
            $this->api_payplug = Payplug::init([
                'secretKey' => $new_token,
                'apiVersion' => '2019-08-06',
            ]);
            HttpClient::setDefaultUserAgentProduct(
                'PayPlug-WooCommerce',
                PAYPLUG_GATEWAY_VERSION,
                sprintf('WooCommerce/%s', WC()->version)
            );
        }
    }

    /**
     * The bearer token resolved by init(), so callers built right after it (see
     * PayplugGateway::init_payplug()) can reuse it instead of calling
     * Api::get_bearer_token() again for the same mode.
     *
     * @return string
     */
    public function get_current_bearer_token(): string
    {
        return $this->bearer_token;
    }

    /**
     * Retrieve payment data from PayPlug API.
     *
     * @param string $transaction_id
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return null|\Payplug\Resource\Payment
     */
    public function payment_retrieve($transaction_id)
    {
        return $this->do_request_with_fallback('\Payplug\Payment::retrieve', $transaction_id);
    }

    /**
     * Create a payment.
     *
     * @param array $data
     *
     * @return null|\Payplug\Resource\Payment
     */
    public function payment_create($data)
    {
        return $this->do_request('\Payplug\Payment::create', [$data]);
    }

    /**
     * Retrieve all refunds associated with a payment.
     *
     * @param string $transaction_id
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return \Payplug\Resource\Refund[]
     */
    public function refund_list($transaction_id)
    {
        return $this->do_request_with_fallback('\Payplug\Refund::listRefunds', $transaction_id);
    }

    /**
     * Retrieve refund data from PayPlug API.
     *
     * @param string $transaction_id
     * @param string $refund_id
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return \Payplug\Resource\Refund
     */
    public function refund_retrieve($transaction_id, $refund_id)
    {
        return $this->do_request_with_fallback('\Payplug\Refund::retrieve', [$transaction_id, $refund_id]);
    }

    /**
     * Create a refund.
     *
     * @param string $transaction_id
     * @param array $data
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return null|\Payplug\Resource\Refund
     *
     * @author Clément Boirie
     */
    public function refund_create($transaction_id, $data)
    {
        return $this->do_request_with_fallback('\Payplug\Refund::create', [$transaction_id, $data]);
    }

    public function validate_jwt($client_data, $jwt)
    {
        return $this->do_request_with_fallback('\Payplug\Authentication::validateJWT', [$client_data, $jwt]);
    }

    /**
     * Invoke PayPlug API. If it fail it switch to the other mode and retry the same request.
     *
     * @param callable $callback
     * @param array $params
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return object
     */
    protected function do_request_with_fallback($callback, $params = [])
    {
        try {
            $response = $this->do_request($callback, $params);
        } catch (NotFoundException $e) {
            try {
                $this->switch_mode();
                $response = $this->do_request($callback, $params);
                $this->restore_mode();
            } catch (\Exception $e) {
                $this->restore_mode();
                throw $e;
            }
        }

        return $response;
    }

    /**
     * Invoke PayPlug API.
     *
     * @param callable $callback
     * @param array $params
     *
     * @return object
     */
    protected function do_request($callback, $params = [])
    {
        if (!is_array($params)) {
            $params = [$params];
        }

        try {
            return call_user_func_array($callback, $params);
        } catch (UnauthorizedException $e) {
            $current_mode = PayplugWoocommerceHelper::check_mode() ? 'live' : 'test';
            $new_token = $this->get_api()->renew_jwt($current_mode);
            if (!empty($new_token)) {
                Payplug::setSecretKey($new_token);
                try {
                    return call_user_func_array($callback, $params);
                } catch (UnauthorizedException $e) {
                    PayplugWoocommerceHelper::payplug_logout();
                    throw $e;
                }
            }
            if (null !== $new_token) {
                PayplugWoocommerceHelper::payplug_logout();
            }
            throw $e;
        }
    }

    /**
     * Reconfigure PayPlug client with new secret keys.
     *
     * @throws \Payplug\Exception\ConfigurationException
     */
    protected function switch_mode(): void
    {
        $switched_mode = 'test' === $this->gateway->get_current_mode() ? 'live' : 'test';
        $new_key = $this->gateway->get_api_key($switched_mode);
        if (empty($new_key)) {
            throw new \Exception(sprintf(
                'No secret key available for the %s mode',
                $switched_mode
            ));
        }

        Payplug::setSecretKey($new_key);
    }

    /**
     * Restore PayPlug client secret keys for the current mode.
     *
     * @throws \Payplug\Exception\ConfigurationException
     */
    protected function restore_mode(): void
    {
        $key = $this->gateway->get_api_key($this->gateway->get_current_mode());
        if (empty($key)) {
            throw new \Exception(sprintf(
                'No secret key available for the %s mode',
                $this->gateway->get_current_mode()
            ));
        }

        Payplug::setSecretKey($key);
    }
}
