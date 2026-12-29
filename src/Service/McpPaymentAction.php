<?php

namespace Payplug\PayplugWoocommerce\Service;

use PayPlugPluginMcp\Actions\PaymentAction;

if (!defined('ABSPATH')) {
    exit;
}

class McpPaymentAction extends PaymentAction
{
    /**
     * @var McpPaymentApi|null
     */
    private $api;

    public function get_api(): McpPaymentApi
    {
        $this->api = $this->api ?: new McpPaymentApi();

        return $this->api;
    }
}
