<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use Payplug\Core\HttpClient;
use Payplug\Exception\ConfigurationNotSetException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Service\McpPaymentApi;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\SdkHttpFake;
use PHPUnit\Framework\TestCase;

class McpPaymentApi_test extends TestCase
{
    private const PATH = '/v1/payments';

    /** @var SdkHttpFake */
    private $fake;
    private $previous_handler;
    private $previous_client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        try {
            $this->previous_client = Payplug::getDefaultConfiguration();
        } catch (ConfigurationNotSetException $e) {
            $this->previous_client = null;
        }
        $this->fake = new SdkHttpFake([self::PATH => [['status' => 201, 'body' => '{"id":"pay_test_1","object":"payment"}']]]);
        HttpClient::$REQUEST_HANDLER = $this->fake;
    }

    protected function tearDown(): void
    {
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        Payplug::setDefaultConfiguration($this->previous_client);
        parent::tearDown();
    }

    public function testPaymentIsSentWithTheLoadedKeyWhenAnotherPluginSetsItsOwn(): void
    {
        $api = new McpPaymentApi();
        $api->load('sk_test_ours');
        Payplug::init(['secretKey' => 'sk_test_other_plugin']);

        $response = $api->createPaymentResource(['amount' => 2000]);

        $this->assertTrue($response['result'], $response['message']);
        $this->assertSame(['Authorization: Bearer sk_test_ours'], $this->fake->requests[self::PATH]);
    }

    public function testNothingIsSentBeforeTheKeyIsLoaded(): void
    {
        Payplug::init(['secretKey' => 'sk_test_other_plugin']);

        $response = (new McpPaymentApi())->createPaymentResource(['amount' => 2000]);

        $this->assertSame([false, null], [$response['result'], $response['resource']]);
        $this->assertSame(0, $this->fake->count(self::PATH));
    }
}
