<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Test\Integration;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * An order is announced in Slack
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class MessageTest extends TestCase
{
    use RunsWorkflows;

    private const TOKEN = 'xoxb-fixture';

    private MockHandler $slack;

    /** @var array<int, array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->holdQueue();
        $this->slack = new MockHandler();
        $this->replaceHttpClient($this->slack, $this->sent);
        $this->om()->get(ConnectionStore::class)->save('Team', 'slack', self::TOKEN);
    }

    public function testAMessageAboutAnOrder(): void
    {
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['notify.slack', [
                'channel' => 'Team/C123',
                'message' => 'Order {{ trigger.increment_id }}: {{ trigger.comment }}',
                'open_button' => true,
            ]],
        ]);
        $this->slack->append(new Response(200, [], '{"ok": true}'));
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Is it <red> & blue?');
        $order->save();
        $this->work();

        self::assertSame(['complete', ['complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        self::assertCount(1, $this->sent);
        $request = $this->sent[0]['request'];
        self::assertSame('slack.com', $request->getUri()->getHost());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame(
            ['C123', 'Order 100000001: Is it &lt;red&gt; &amp; blue?'],
            [$body['channel'], $body['text']]
        );
        self::assertStringContainsString(
            '/sales/order/view/order_id/' . $order->getId(),
            end($body['blocks'])['elements'][0]['url']
        );
    }

    public function testAChannelThatIsGoneFailsWithoutTheAccess(): void
    {
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['notify.slack', ['channel' => 'Team/C404', 'message' => 'Hello']],
            ['order.add_comment', ['comment' => 'Announced']],
        ]);
        $this->slack->append(new Response(200, [], '{"ok": false, "error": "channel_not_found"}'));
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Go');
        $order->save();
        $this->work();

        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertNotSame('', $this->onlyRun($id)['error']);
        $stored = $this->db()->fetchAll('SELECT * FROM ' . $this->table('mageos_workflow_execution_step'));
        self::assertStringNotContainsString(self::TOKEN, (string) json_encode([$stored, $this->runs($id)]));
    }
}
