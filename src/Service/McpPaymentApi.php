<?php

namespace Payplug\PayplugWoocommerce\Service;

use Payplug\Exception\HttpException;
use Payplug\Payment;
use Payplug\Payplug;
use PayPlugPluginMcp\Utilities\Services\Api as McpApi;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The dependency only returns the message and code of a failed call: this class also keeps the answer of the API.
 */
class McpPaymentApi extends McpApi
{
    private const PHONE_FIELDS = ['mobile_phone_number', 'landline_phone_number'];

    /**
     * @var HttpException|null
     */
    private $http_error;

    /**
     * @var Payplug|null Client set by load(), kept because another plugin can replace the default one of the SDK
     */
    private $client;

    public function load(string $bearer_token): self
    {
        parent::load($bearer_token);
        $this->client = Payplug::getDefaultConfiguration();

        return $this;
    }

    public function createPaymentResource(array $datas): array
    {
        $this->http_error = null;

        try {
            if (null === $this->client) {
                throw new \RuntimeException('API Payplug must be initialized.');
            }

            return [
                'code' => 200,
                'message' => 'OK',
                'resource' => Payment::create($this->withoutEmptyPhones($datas), $this->client),
                'result' => true,
            ];
        } catch (\Exception $e) {
            $this->http_error = $e instanceof HttpException ? $e : null;

            return [
                'code' => $e->getCode(),
                'message' => $e->getMessage(),
                'resource' => null,
                'result' => false,
            ];
        }
    }

    /**
     * @return HttpException|null Answer of the API to the last creation, when it was an HTTP error
     */
    public function getHttpError(): ?HttpException
    {
        return $this->http_error;
    }

    /**
     * The dependency sends the phone fields even when empty, which the API refuses.
     */
    private function withoutEmptyPhones(array $datas): array
    {
        foreach (['billing', 'shipping'] as $address) {
            foreach (self::PHONE_FIELDS as $field) {
                if (empty($datas[$address][$field])) {
                    unset($datas[$address][$field]);
                }
            }
        }

        return $datas;
    }
}
