<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Engine;

use Magento\Framework\MessageQueue\ConsumerFactory;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use Magento\MysqlMq\Model\QueueManagement;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Engine\LoopRunner;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Magento's own consumers read the messages from the database, nothing in between is replaced
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order_list.php
 */
class RealConsumersTest extends TestCase
{
    use RunsWorkflows;

    /** @var array<string, string> consumer => its queue */
    private const CONSUMERS = [
        'event.trigger.consumer' => 'event.trigger',
        Dispatcher::TOPIC_EXECUTE => Dispatcher::TOPIC_EXECUTE,
        Dispatcher::TOPIC_RESUME => Dispatcher::TOPIC_RESUME,
    ];

    /** @var array<string, int> messages per queue */
    private array $messages = [];

    protected function setUp(): void
    {
        foreach (array_keys(self::CONSUMERS) as $name) {
            $connection = $this->om()->get(ConfigInterface::class)->getConsumer($name)->getConnection();
            if ($connection !== 'db') {
                self::markTestSkipped(sprintf('Needs the queue in the database, %s uses %s', $name, $connection));
            }
        }
        $this->commit();
        $this->consume();
        $this->messages = [];
    }

    /**
     * The step comments on orders, and comments start the workflow
     */
    public function testAnEventStartsOneRunForEachRelatedOrder(): void
    {
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['order.add_comment', ['comment' => 'Same address as {{ trigger.origin.entity_id }}']],
        ]);
        $workflows = $this->om()->get(WorkflowRepositoryInterface::class);
        $workflow = $workflows->getById($id);
        $workflow->setFanOut((string) json_encode(['relation' => 'order.orders_by_email', 'cap' => 10]));
        $workflows->save($workflow);

        $orders = $this->getOrders('customer@null.com');
        self::assertGreaterThan(2, count($orders));
        $order = $this->seededOrder()->load($orders[0]);
        $order->addCommentToStatusHistory('Go');
        $order->save();
        $this->consume();

        $runs = $this->runs($id);
        $entities = array_column($runs, 'entity');
        sort($entities);
        self::assertSame(array_slice($orders, 1), $entities, (string) json_encode($this->messages));
        self::assertSame(['complete'], array_values(array_unique(array_column($runs, 'status'))));
        self::assertSame(array_fill_keys($orders, 1), $this->countComments($orders));
        self::assertGreaterThan(1, $this->messages['event.trigger'], 'The comments of the step were events, too');
    }

    public function testALoopThatTakesTooLongGoesOnInTheNextMessage(): void
    {
        // Every item takes longer than a message may
        $this->om()->addSharedInstance(
            $this->om()->create(LoopRunner::class, ['secondsPerMessage' => 0]),
            LoopRunner::class
        );
        $orders = $this->getOrders('customer@null.com');
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 5,
            'entry' => 'find',
            'steps' => [
                'find' => ['type' => 'action', 'action' => 'data.find_orders', 'config' => [
                    'conditions' => (string) json_encode(['aggregator' => 'all', 'conditions' => [
                        ['attribute' => 'customer_email', 'operator' => '==', 'value' => 'customer@null.com'],
                    ]]),
                    'sort' => 'entity_id',
                    'direction' => 'asc',
                ], 'next' => 'loop'],
                'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'note', 'next' => 'after'],
                'note' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => [
                    'comment' => '{{ loop.index }} of {{ steps.find.count }}: {{ item.increment_id }}',
                ], 'next' => null],
                'after' => ['type' => 'action', 'action' => 'flow.log', 'config' => [
                    'message' => '{{ steps.loop.succeeded }} of {{ steps.loop.count }}',
                ], 'next' => null],
            ],
        ]]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            $orders[0],
            1,
            ['entity_id' => $orders[0]]
        );
        $this->om()->get(\Magento\Framework\MessageQueue\PublisherInterface::class)
            ->publish(Dispatcher::TOPIC_EXECUTE, (string) $execution->getExecutionId());
        $this->consume();

        $run = $this->onlyRun((int) $workflow->getWorkflowId());
        self::assertSame('complete', $run['status'], $run['error']);
        $count = count($orders);
        self::assertSame("$count of $count", $run['output']['message']);
        self::assertSame($count, $this->messages[Dispatcher::TOPIC_EXECUTE], 'One message for each item');
        self::assertSame(array_fill_keys($orders, 1), $this->countComments($orders));
        self::assertCount($count + 3, $run['steps']);
    }

    /**
     * Until all queues are empty
     */
    private function consume(): void
    {
        do {
            $this->commit();
            $isEmpty = true;
            foreach (self::CONSUMERS as $consumer => $queue) {
                $waiting = $this->countWaiting($queue);
                if ($waiting > 0) {
                    $isEmpty = false;
                    $this->messages[$queue] = ($this->messages[$queue] ?? 0) + $waiting;
                    self::assertLessThan(100, $this->messages[$queue], 'It never ends');
                    $this->om()->get(ConsumerFactory::class)->get($consumer)->process($waiting);
                }
            }
        } while (!$isEmpty);
    }

    private function countWaiting(string $queue): int
    {
        return (int) $this->db()->fetchOne(
            $this->db()->select()
                ->from(['message' => $this->table('queue_message_status')], ['COUNT(*)'])
                ->join(['queue' => $this->table('queue')], 'queue.id = message.queue_id', [])
                ->where('queue.name = ?', $queue)
                ->where('message.status = ?', QueueManagement::MESSAGE_STATUS_NEW)
        );
    }

    /**
     * @return int[]
     */
    private function getOrders(string $email): array
    {
        return array_map('intval', $this->db()->fetchCol(
            'SELECT entity_id FROM ' . $this->table('sales_order') . ' WHERE customer_email = ? ORDER BY entity_id',
            [$email]
        ));
    }

    /**
     * @param int[] $orders
     * @return array<int, int> by order
     */
    private function countComments(array $orders): array
    {
        return array_map('intval', $this->db()->fetchPairs(
            $this->db()->select()
                ->from($this->table('sales_order_status_history'), ['parent_id', 'COUNT(*)'])
                ->where('parent_id IN (?)', $orders)
                ->group('parent_id')
                ->order('parent_id')
        ));
    }
}
