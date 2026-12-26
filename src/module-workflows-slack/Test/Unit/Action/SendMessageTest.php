<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Test\Unit\Action;

use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\ArrayCache;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\ServiceClientStub;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSlack\Action\SendMessage;
use MageOS\WorkflowsSlack\Model\ChannelOptionSource;
use MageOS\WorkflowsSlack\Model\SlackApi;
use PHPUnit\Framework\TestCase;

class SendMessageTest extends TestCase
{
    private const CONFIG = ['channel' => 'Team/C1', 'message' => 'New order 1'];

    private ServiceClientStub $client;
    private ConnectionStoreStub $store;
    private ServiceAnswer $answer;
    private SendMessage $action;

    public function setUp(): void
    {
        $this->answer = new ServiceAnswer(200, ['ok' => true]);
        $this->client = new ServiceClientStub(fn (): ServiceAnswer => $this->answer);
        $this->store = new ConnectionStoreStub();
        $this->store->save('Team', 'slack', 'xoxb-1');
        $api = new SlackApi($this->client);
        $this->action = new SendMessage(
            $api,
            $this->store,
            new ChannelOptionSource($api, $this->store, new ArrayCache()),
            new LoopItems(new StubScopeConfig()),
            new StubBackendUrl(),
            new FakeOnceGuard()
        );
    }

    public function testSendsTheMessageWithTheTokenOfTheAccount(): void
    {
        $result = $this->action->execute($this->ctx(), self::CONFIG);

        $this->assertTrue($result->isSuccess());
        $request = $this->client->requests[0];
        $this->assertSame('https://slack.com/api/chat.postMessage', $request['url']);
        $this->assertSame('Bearer xoxb-1', $request['headers']['Authorization']);
        $this->assertSame(
            ['channel' => 'C1', 'text' => 'New order 1', 'unfurl_links' => false, 'unfurl_media' => false],
            json_decode($request['body'], true)
        );
    }

    public function testAddsTheButtonAndSplitsLongMessagesIntoBlocks(): void
    {
        $this->action->execute(
            $this->ctx(),
            ['message' => str_repeat('ä', 3001), 'open_button' => '1'] + self::CONFIG
        );

        $blocks = json_decode($this->client->requests[0]['body'], true)['blocks'];
        $this->assertSame(['section', 'section', 'actions'], array_column($blocks, 'type'));
        $this->assertSame(3000, mb_strlen($blocks[0]['text']['text']));
        $this->assertStringContainsString('sales/order/view/order_id/7', $blocks[2]['elements'][0]['url']);
    }

    public function testCutsLongMessagesBetweenLinesOrWords(): void
    {
        $line = str_repeat('word ', 399) . 'end.';
        $this->action->execute($this->ctx(), [
            'message' => $line . "\n" . $line . "\n\n" . str_repeat('ten chars ', 400),
            'open_button' => '1',
        ] + self::CONFIG);

        $blocks = json_decode($this->client->requests[0]['body'], true)['blocks'];
        $texts = array_column(array_column($blocks, 'text'), 'text');
        $this->assertSame([$line, $line], array_slice($texts, 0, 2));
        $this->assertSame(['chars', 'chars'], array_map(static fn (string $text): string => substr($text, -5), [
            $texts[2],
            $texts[3],
        ]));
        $this->assertSame(['section', 'section', 'section', 'section', 'actions'], array_column($blocks, 'type'));
    }

    public function testAMessageThatIsTooLongIsCut(): void
    {
        $lines = str_repeat(str_repeat('ä', 99) . "\n", 500);
        $this->assertTrue($this->action->execute($this->ctx(), ['message' => $lines] + self::CONFIG)->isSuccess());

        $sent = json_decode($this->client->requests[0]['body'], true)['text'];
        $this->assertSame(39901, mb_strlen($sent), 'as many whole lines as fit');
        $this->assertSame("ä\n…", mb_substr($sent, -3));
    }

    public function testSaysWhenNoWorkspaceIsConnected(): void
    {
        $this->assertNull($this->action->getMissingSetup());

        $this->store->delete('Team');
        $this->assertStringContainsString('Needs a Slack workspace', $this->action->getMissingSetup()['text']);
    }

    public function testNoButtonWhenThereIsNothingToOpen(): void
    {
        $this->action->execute($this->ctx('customer'), ['open_button' => '1'] + self::CONFIG);

        $this->assertFalse(isset(json_decode($this->client->requests[0]['body'], true)['blocks']));
    }

    public function testNothingIsSentTwiceForOneStep(): void
    {
        $this->action->execute($this->ctx(), self::CONFIG);

        $this->assertSame('skipped', $this->action->execute($this->ctx(), self::CONFIG)->getStatus());
        $this->assertCount(1, $this->client->requests);
    }

    public function testTriesAgainLaterOnlyWhenThatCanHelp(): void
    {
        $this->answer = new ServiceAnswer(429, ['ok' => false, 'error' => 'ratelimited']);
        $result = $this->action->execute($this->ctx(), self::CONFIG);
        $this->assertTrue($result->isRetryable());
        $this->assertStringContainsString('too many requests', (string) $result->getError());

        // The next attempt isn't mistaken for a message that was sent
        $this->answer = new ServiceAnswer(200, ['ok' => false, 'error' => 'not_in_channel']);
        $result = $this->action->execute($this->ctx(), self::CONFIG);
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('/invite', (string) $result->getError());
    }

    public function testMistakesAreExplained(): void
    {
        $mistakes = [
            '"Channel" is empty' => ['channel' => ''],
            '"Message" is empty' => ['message' => ''],
            '"Gone" is not connected' => ['channel' => 'Gone/C1'],
        ];
        foreach ($mistakes as $text => $config) {
            $result = $this->action->execute($this->ctx(), $config + self::CONFIG);
            $this->assertStringContainsString($text, (string) $result->getError());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertSame([], $this->client->requests);
    }

    public function testTheTestModeSendsNothing(): void
    {
        $result = $this->action->simulate($this->ctx(), ['message' => 'A &amp; B &lt;3'] + self::CONFIG);

        $this->assertSame('Send "A & B <3" to Team/C1 in Slack', $result->getOutput()['would']);
        $this->assertSame([], $this->client->requests);
    }

    private function ctx(string $entityType = 'sales_order'): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7), [], [], ['entity_type' => $entityType]);
    }
}
