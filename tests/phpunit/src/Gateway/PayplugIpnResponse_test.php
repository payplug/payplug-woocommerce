<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Gateway;

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payplug\Core\HttpClient;
use Payplug\Core\IHttpRequest;
use Payplug\Exception\ConnectionException;
use Payplug\Exception\PayplugServerException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugIpnResponse;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\PhpInputStream;
use PHPUnit\Framework\TestCase;

class PayplugIpnResponse_test extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var PayplugIpnResponse */
    private $ipn;

    /** @var mixed */
    private $previous_handler;

    /** @var array logger and logging flag of PayplugGateway */
    private $previous_logging;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous_handler = HttpClient::$REQUEST_HANDLER;
        $this->ipn = new PayplugIpnResponse(new PayplugGateway());
        // The handler exits right after logging a refusal: this logger throws so that the test regains control.
        $this->previous_logging = $this->set_logging(new class () extends \WC_Logger {
            public function log($level, $message, $context = []): void
            {
                throw new \LogicException("$level: $message");
            }
        }, true);
        Payplug::init(['secretKey' => 'sk_test_ipn', 'apiVersion' => '2019-08-06']);
    }

    protected function tearDown(): void
    {
        $this->set_logging(...$this->previous_logging);
        remove_action('woocommerce_api_paypluggateway', [$this->ipn, 'handle_ipn_response']);
        HttpClient::$REQUEST_HANDLER = $this->previous_handler;
        Payplug::setDefaultConfiguration(null);
        parent::tearDown();
    }

    /**
     * @dataProvider unusableNotifications
     */
    public function testUnusableNotificationIsLoggedWithoutCallingTheApi(string $body, string $reason): void
    {
        HttpClient::$REQUEST_HANDLER = \Mockery::mock(IHttpRequest::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("error: Error while parsing IPN payload : $reason");

        $this->receive($body);
    }

    public function unusableNotifications(): array
    {
        $invalid_id = 'Invalid resource identifier.';

        return [
            'not JSON' => ['{', 'Request body is not valid JSON.'],
            'payment id "."' => ['{"object":"payment","id":"."}', $invalid_id],
            'payment id ".."' => ['{"object":"payment","id":".."}', $invalid_id],
            'payment id as a list' => ['{"object":"payment","id":["pay_1"]}', $invalid_id],
            'empty refund id' => ['{"object":"refund","id":"","payment_id":"pay_1"}', $invalid_id],
            'refund of the payment ".."' => ['{"object":"refund","id":"re_1","payment_id":".."}', $invalid_id],
        ];
    }

    /**
     * @dataProvider apiFailures
     */
    public function testApiFailureIsNotSwallowedSoThatTheNotificationIsSentAgain(int $status, int $curl_error, string $exception): void
    {
        HttpClient::$REQUEST_HANDLER = \Mockery::mock(IHttpRequest::class, [
            'setopt' => true,
            'exec' => $curl_error ? false : '{}',
            'getinfo' => $status,
            'errno' => $curl_error,
            'error' => '',
            'close' => null,
        ]);

        $this->expectException($exception);

        $this->receive('{"object":"payment","id":"pay_1"}');
    }

    public function apiFailures(): array
    {
        return [
            'server error' => [503, 0, PayplugServerException::class],
            'timeout' => [0, CURLE_OPERATION_TIMEOUTED, ConnectionException::class],
        ];
    }

    private function receive(string $body): void
    {
        PhpInputStream::with_body($body, [$this->ipn, 'handle_ipn_response']);
    }

    private function set_logging($log, $enabled): array
    {
        $previous = [];
        foreach (['log' => $log, 'log_enabled' => $enabled] as $name => $value) {
            $property = new \ReflectionProperty(PayplugGateway::class, $name);
            $property->setAccessible(true);
            $previous[] = $property->getValue();
            $property->setValue(null, $value);
        }

        return $previous;
    }
}
