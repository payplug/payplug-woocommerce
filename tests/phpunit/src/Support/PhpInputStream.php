<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Support;

/**
 * Stream wrapper that serves a chosen request body to code reading php://input.
 */
class PhpInputStream
{
    /**
     * @var resource|null set by PHP
     */
    public $context;

    /**
     * @var string
     */
    private static $body = '';

    /**
     * @var int
     */
    private $position = 0;

    /**
     * Every php:// stream is replaced while $callback runs.
     */
    public static function with_body(string $body, callable $callback): void
    {
        self::$body = $body;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);

        try {
            $callback();
        } finally {
            stream_wrapper_restore('php');
        }
    }

    public function stream_open(string $path): bool
    {
        return 'php://input' === $path;
    }

    public function stream_read(int $count): string
    {
        $chunk = (string) substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    public function stream_stat(): array
    {
        return [];
    }
}
