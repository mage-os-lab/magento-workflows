<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Integration;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use MageOS\AiBase\Model\Client\ClientFactory;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The AI reads what a customer wrote. Only the way to the provider is replaced.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class AskAiTest extends TestCase
{
    use RunsWorkflows;

    /** @var array<int, array{url: string, body: string}> */
    private array $sent = [];

    /** @var MockResponse[] */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->needsModule('MageOS_AiBase');
        $this->holdQueue();
        $config = $this->om()->get(MutableScopeConfigInterface::class);
        $config->setValue('mageos_ai/services/configuration', (string) json_encode(['_1' => ['anthropic' => [
            'enabled' => '1',
            'api_key' => $this->om()->get(EncryptorInterface::class)->encrypt('sk-ant-secret'),
            'model' => 'claude-test',
        ]]]), 'store', 'default');
        $config->setValue('mageos_workflows/ai/requests_per_day', 2);
        $this->om()->addSharedInstance($this->om()->create(ClientFactory::class, [
            'httpClient' => new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                $this->sent[] = ['url' => $method . ' ' . $url, 'body' => (string) $options['body']];
                return array_shift($this->answers);
            }),
        ]), ClientFactory::class);
    }

    public function testTheAnswerIsUsedByTheNextStep(): void
    {
        $id = $this->start();
        $this->answers = [$this->answer('angry')];
        $this->work();

        self::assertSame(['complete', ['complete', 'complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('api.anthropic.com', $this->sent[0]['url']);
        self::assertStringContainsString('Where is my order?', $this->sent[0]['body']);
        $comments = array_map(
            static fn ($comment): string => (string) $comment->getComment(),
            array_values($this->seededOrder()->getStatusHistories())
        );
        self::assertContains('This is angry', $comments);
        self::assertStringNotContainsString('sk-ant-secret', (string) json_encode($this->onlyRun($id)));
    }

    public function testAnAnswerNobodyAllowedFailsAndTheDailyLimitHolds(): void
    {
        $id = $this->start();
        $this->answers = [$this->answer('Well, it depends'), $this->answer('Maybe')];
        $this->work();
        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertStringContainsString('didn\'t pick one of your answers', $this->onlyRun($id)['error']);

        $next = $this->start();
        $this->work();
        self::assertStringContainsString('made 2 AI requests today', $this->onlyRun($next)['error']);
        self::assertCount(2, $this->sent);
    }

    private function start(): int
    {
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['ai.ask', ['question' => 'How does this sound? {{ trigger.comment }}', 'answers' => 'angry,happy']],
            ['order.add_comment', ['comment' => 'This is {{ steps.s1.answer }}']],
        ]);
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Where is my order?');
        $order->save();
        return $id;
    }

    private function answer(string $text): MockResponse
    {
        return new MockResponse((string) json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
        ]), ['response_headers' => ['content-type' => 'application/json']]);
    }
}
