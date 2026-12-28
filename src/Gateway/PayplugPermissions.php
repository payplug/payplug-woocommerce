<?php

namespace Payplug\PayplugWoocommerce\Gateway;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

use Payplug\Authentication;
use Payplug\Exception\HttpException;
use Payplug\Exception\PayplugException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;

class PayplugPermissions
{
    public const OPTION_NAME = 'payplug_permission';
    public const LIVE_MODE = 'use_live_mode';
    public const SAVE_CARD = 'can_save_cards';
    public const USE_ONEY = 'can_use_oney';

    /**
     * The current mode for the gateway.
     *
     * @var string
     */
    private $gateway_mode;

    /**
     * The current key for account permissions.
     *
     * @var string
     */
    private $current_key;

    /**
     * @var array
     */
    private $permissions;

    /**
     * PayplugPermissions constructor.
     *
     * @param PayplugGateway $gateway
     * @param string|null $bearer_token Already-resolved bearer token for the gateway's
     *                                  current mode (see PayplugGateway::init_payplug()).
     *                                  Resolved here if not given.
     */
    public function __construct(PayplugGateway $gateway, ?string $bearer_token = null)
    {
        $this->gateway_mode = $gateway->get_configuration()->get_option('mode') ? 'live' : 'test';

        // get_bearer_token() refreshes the JWT if it's close to expiry (OAuth2 accounts).
        $this->current_key = $bearer_token ?? (string) $gateway->get_api()->get_bearer_token($this->gateway_mode);
        $this->load_permissions();
    }

    /**
     * Get all permissions.
     *
     * @return array
     */
    public function get_permissions()
    {
        return $this->permissions;
    }

    /**
     * Check if user has specific permission.
     *
     * @param string $user_can
     *
     * @return bool
     */
    public function has_permissions($user_can)
    {
        if (empty($user_can)) {
            return false;
        }

        return isset($this->permissions[$user_can]) && true === $this->permissions[$user_can];
    }

    /**
     * Delete permissions for the current mode.
     *
     * @return bool
     */
    public function clear_permissions()
    {
        delete_transient($this->get_retry_key());

        return delete_transient($this->get_key());
    }

    /**
     * Load permissions for the current mode.
     */
    protected function load_permissions()
    {
        $payplug_permissions = get_transient($this->get_key());
        if (!empty($payplug_permissions)) {
            $this->permissions = $payplug_permissions;

            return true;
        }

        if (empty($this->current_key)) {
            return false;
        }

        if ($this->is_retry_pending()) {
            $this->permissions = [];

            return false;
        }

        try {
            $response = Authentication::getPermissions(new Payplug($this->current_key));
            if (empty($response)) {
                // Nothing to cache: wait a minute, as after a failure, so each gateway does not call the API again.
                $this->permissions = [];
                $this->delay_next_request();

                return false;
            }

            $this->permissions = $response;
            set_transient($this->get_key(), $this->permissions, DAY_IN_SECONDS);

            return true;
        } catch (PayplugException $e) {
            $this->permissions = [];
            $this->handle_failure($e);
        }

        return false;
    }

    /**
     * React to a failed permissions request.
     *
     * Only a refused key (401, or 403 with an API error body) logs the merchant out. Any other failure (API
     * unreachable, server error, reply that is not JSON, 403 from a proxy or firewall) is temporary: the settings are kept and the same key is not tried again for a minute,
     * so an outage does not make every gateway call the API on every page.
     *
     * @param PayplugException $e
     */
    private function handle_failure(PayplugException $e): void
    {
        // Only HttpException has an error object, and it is null when the reply is not JSON.
        $error = $e instanceof HttpException ? $e->getErrorObject() : null;

        // Not PayplugGateway::log(): the gateway sets its logging flag after building this object, so the first
        // gateway of a request would drop the message.
        wc_get_logger()->error(
            sprintf('Account request error from PayPlug API : %s', !empty($error) ? wc_print_r($error, true) : $e->getMessage()),
            ['source' => 'payplug_gateway']
        );

        // A 403 without an API error body comes from something between the shop and the API (proxy, firewall, CDN).
        $is_refused_key = $e instanceof HttpException
            && (401 === (int) $e->getCode() || (403 === (int) $e->getCode() && !empty($error)));

        if ($is_refused_key) {
            PayplugWoocommerceHelper::payplug_logout();

            return;
        }

        $this->delay_next_request();
    }

    /**
     * Do not request the permissions again with the current key for a minute.
     */
    private function delay_next_request(): void
    {
        set_transient($this->get_retry_key(), $this->get_key_hash(), MINUTE_IN_SECONDS);
    }

    /**
     * Check if the current key already failed less than a minute ago.
     * A new login or a refreshed token is another key, so it is not delayed.
     *
     * @return bool
     */
    private function is_retry_pending()
    {
        $failed_key_hash = get_transient($this->get_retry_key());

        return is_string($failed_key_hash) && hash_equals($failed_key_hash, $this->get_key_hash());
    }

    /**
     * Hash of the current key, so the key itself is not stored.
     *
     * @return string
     */
    private function get_key_hash()
    {
        return hash('sha256', $this->current_key);
    }

    /**
     * Build the key of the transient that delays the next call after a failure.
     *
     * @return string
     */
    private function get_retry_key()
    {
        return $this->get_key() . '_retry';
    }

    /**
     * Build the key to retrieve the permissions.
     *
     * @return string
     */
    protected function get_key()
    {
        return self::OPTION_NAME . '_' . $this->gateway_mode;
    }
}
