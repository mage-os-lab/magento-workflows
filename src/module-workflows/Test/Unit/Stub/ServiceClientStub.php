<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Model\Connection\ServiceClient;

/**
 * Answers with what the test expects and remembers the requests
 */
class ServiceClientStub extends ServiceClient
{
    /** @var array<int, array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /**
     * @param \Closure(string, string, string): ServiceAnswer $handler method, URL, body
     */
    public function __construct(private readonly \Closure $handler)
    {
    }

    public function send(
        string $service,
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $usualBreak = 0
    ): ServiceAnswer {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return ($this->handler)($method, $url, $body);
    }
}
