<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Connection;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\RequestOptions;
use MageOS\Workflows\Model\Connection\ServiceClient;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake\FakeRequest;
use MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake\FakeResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

class ServiceClientTest extends TestCase
{
    /** @var array<int, ResponseInterface|\Exception> */
    private array $answers = [];
    /** @var array<int, array<string, mixed>> */
    private array $options = [];
    /** @var int[] */
    private array $breaks = [];

    public function testDecodesTheAnswer(): void
    {
        $this->answers = [new FakeResponse(400, '{"error": "no"}'), new FakeResponse(502, '<html>')];

        $answer = $this->client()->send('Chat', 'POST', 'https://chat.example/x', ['A' => 'b'], '{}');
        $this->assertSame([400, ['error' => 'no']], [$answer->status, $answer->data]);
        $this->assertSame([], $this->client()->send('Chat', 'GET', 'https://chat.example/x')->data);
        $this->assertFalse($this->options[0][RequestOptions::ALLOW_REDIRECTS]);
    }

    public function testAShortBreakIsWaitedFor(): void
    {
        $this->answers = [new FakeResponse(429, '', ['Retry-After' => '7']), new FakeResponse(200, '{"ok": true}')];

        $this->assertSame(200, $this->client()->send('Chat', 'GET', 'https://chat.example/')->status);
        $this->answers = [new FakeResponse(429), new FakeResponse(429)];
        $this->client()->send('Chat', 'GET', 'https://chat.example/', usualBreak: 20);
        $this->assertSame([7, 20], $this->breaks);
    }

    public function testALongBreakIsNot(): void
    {
        $this->answers = [new FakeResponse(429, '', ['Retry-After' => '31']), new FakeResponse(429)];

        $this->assertSame(429, $this->client()->send('Chat', 'GET', 'https://chat.example/')->status);
        $this->client()->send('Chat', 'GET', 'https://chat.example/');
        $this->assertSame([], $this->breaks);
    }

    public function testKnowsWhetherTheRequestWasSent(): void
    {
        foreach ([[0.0, false, 'can\'t be reached'], [0.2, true, 'didn\'t answer in time']] as [$time, $isSent, $text]) {
            $this->answers = [new ConnectException('x', new FakeRequest(), null, ['pretransfer_time' => $time])];
            try {
                $this->client()->send('Chat', 'GET', 'https://chat.example/');
                $this->fail('No answer must be reported');
            } catch (ServiceException $e) {
                $this->assertTrue($e->isTemporary());
                $this->assertSame($isSent, $e->isUnclear());
                $this->assertStringContainsString($text, $e->getMessage());
            }
        }
    }

    private function client(): ServiceClient
    {
        $http = new class (function (array $options): ResponseInterface {
            $this->options[] = $options;
            $answer = array_shift($this->answers);
            return $answer instanceof \Exception ? throw $answer : $answer;
        }) extends Client {
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function request(string $method, $uri = '', array $options = []): ResponseInterface
            {
                return ($this->handler)($options);
            }
        };
        return new class ($http, function (int $seconds): void {
            $this->breaks[] = $seconds;
        }) extends ServiceClient {
            public function __construct(Client $http, private readonly \Closure $onPause)
            {
                parent::__construct($http);
            }

            protected function pause(int $seconds): void
            {
                ($this->onPause)($seconds);
            }
        };
    }
}
