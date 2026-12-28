<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Support;

use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;

/**
 * Logger of PayplugGateway::log() between start() and stop(), recording each entry instead of writing it.
 */
class GatewayLogSpy extends \WC_Logger
{
    /**
     * @var array[] level and message of each entry
     */
    public $entries = [];

    /**
     * @var array logger and logging flag of PayplugGateway before start()
     */
    private $previous = [];

    /**
     * @var callable|null filter that makes wc_get_logger() return this spy
     */
    private $filter;

    public static function start(): self
    {
        $spy = new self();
        $spy->previous = self::swap($spy, true);

        return $spy;
    }

    public function stop(): void
    {
        remove_filter('woocommerce_logging_class', $this->filter, 10);
        self::swap(...$this->previous);
    }

    /**
     * Also record what is logged through wc_get_logger() directly, until stop().
     */
    public function capture_wc_logger(): self
    {
        $this->filter = fn () => $this;
        add_filter('woocommerce_logging_class', $this->filter);

        return $this;
    }

    /**
     * Turn the PayplugGateway::log() flag off, as it is on the first gateway built in a request.
     */
    public function gateway_logging_off(): void
    {
        self::swap($this, false);
    }

    public function log($level, $message, $context = []): void
    {
        $this->entries[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    /**
     * @param \WC_Logger_Interface|null $log
     * @param bool|null $enabled
     *
     * @return array the logger and logging flag replaced
     */
    private static function swap($log, $enabled): array
    {
        $swap = \Closure::bind(static function ($log, $enabled): array {
            $previous = [PayplugGateway::$log, PayplugGateway::$log_enabled];
            PayplugGateway::$log = $log;
            PayplugGateway::$log_enabled = $enabled;

            return $previous;
        }, null, PayplugGateway::class);

        return $swap($log, $enabled);
    }
}
