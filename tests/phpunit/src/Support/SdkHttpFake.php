<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Support;

use Payplug\Core\IHttpRequest;

/**
 * Request handler of the SDK answering by URL path and recording each request. Nothing is ever sent: a path
 * without a reply is an error.
 */
final class SdkHttpFake implements IHttpRequest
{
    /**
     * @var array<string, string[]> Authorization header of each request, by path
     */
    public $requests = [];

    /**
     * @var array<string, string[]> body of each request, by path
     */
    public $bodies = [];

    /**
     * @var array<string, array[]> replies still to give by path; the last one is repeated
     */
    private $replies;

    /**
     * @var array options of the request being built
     */
    private $options = [];

    /**
     * @var array reply to the last request
     */
    private $reply = [];

    /**
     * @param array<string, array<array{body:mixed, status:int, errno?:int, error?:string}>> $replies
     */
    public function __construct(array $replies)
    {
        $this->replies = $replies;
    }

    public function count(string $path): int
    {
        return count($this->requests[$path] ?? []);
    }

    public function setopt($option, $value)
    {
        $this->options[$option] = $value;

        return true;
    }

    public function exec()
    {
        $path = (string) parse_url($this->options[CURLOPT_URL], PHP_URL_PATH);
        if (empty($this->replies[$path])) {
            throw new \LogicException('No reply for ' . $path);
        }
        $authorization = array_values(preg_grep('/^Authorization: /', $this->options[CURLOPT_HTTPHEADER]));
        $this->requests[$path][] = $authorization[0] ?? '';
        $this->bodies[$path][] = (string) ($this->options[CURLOPT_POSTFIELDS] ?? '');
        $this->reply = 1 < count($this->replies[$path]) ? array_shift($this->replies[$path]) : $this->replies[$path][0];

        return $this->reply['body'];
    }

    public function getinfo($option)
    {
        return $this->reply['status'];
    }

    public function close(): void
    {
        $this->options = [];
    }

    public function error()
    {
        return $this->reply['error'] ?? '';
    }

    public function errno()
    {
        return $this->reply['errno'] ?? 0;
    }
}
