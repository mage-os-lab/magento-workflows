<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\WorkflowsSales\Model\AbandonedCartDetector;
use MageOS\WorkflowsSales\Model\AgedRecords;
use MageOS\WorkflowsSales\Model\UnpaidInvoiceDetector;
use MageOS\WorkflowsSales\Setup\Patch\Data\KeepPublishedAges;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Integration\RecordsEvents;
use PHPUnit\Framework\TestCase;

/**
 * Each workflow decides after how many hours a cart counts as abandoned, and after how many days an invoice
 * is overdue.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class AgedRecordsTest extends TestCase
{
    use RecordsEvents;

    private const CART = AbandonedCartDetector::EVENT_NAME;
    private const INVOICE = UnpaidInvoiceDetector::EVENT_NAME;

    private ResourceConnection $resource;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->resource = $objectManager->get(ResourceConnection::class);
        $this->recordEvents();
    }

    public function testEachWorkflowGetsItsOwnHours(): void
    {
        $three = $this->workflow(self::CART, ['hours' => '3']);
        $day = $this->workflow(self::CART, ['hours' => 24]);
        $shop = $this->workflow(self::CART);
        $this->workflow(self::CART, ['hours' => 48], WorkflowInterface::STATUS_DISABLED);
        $this->detect();
        $this->assertSame([], $this->getEvents(), 'A workflow that was just switched on leaves old carts alone');

        $carts = [
            'fresh' => $this->cart('2 hours'),
            'three' => $this->cart('185 minutes'),
            'four' => $this->cart('5 hours'),
            'day' => $this->cart('25 hours'),
        ];
        $this->cart('5 hours', ['is_active' => 0]);
        $this->cart('5 hours', ['items_count' => 0]);
        $this->cart('5 hours', ['customer_email' => null]);
        $this->timePasses(self::CART, 3600 * 30);
        $this->detect();

        $this->assertEqualsCanonicalizing([
            [$carts['three'], 3], [$carts['four'], 3], [$carts['day'], 3],
            [$carts['four'], 4], [$carts['day'], 4],
            [$carts['day'], 24],
        ], $this->getEvents());

        $this->assertSame([$three], $this->getStarted(self::CART, ['entity_id' => $carts['three'], 'hours' => 3]));
        $this->assertSame([$shop], $this->getStarted(self::CART, ['entity_id' => $carts['day'], 'hours' => 4]));
        $this->assertSame([$day], $this->getStarted(self::CART, ['entity_id' => $carts['day'], 'hours' => 24]));

        $this->queue->events = [];
        $this->timePasses(self::CART, 3600 * 30);
        $this->detect();
        $this->assertSame([], $this->getEvents(), 'Once per cart and number of hours');
    }

    public function testWaitsAndOtherSubscribersGetTheShopAgeEvenWhenTheWorkflowHasItsOwn(): void
    {
        $publisher = Bootstrap::getObjectManager()->get(EventPublisher::class);
        $id = $this->workflow(self::CART, ['hours' => 17]);
        $this->workflow(self::CART, ['hours' => '17']);
        self::assertSame([17], $publisher->getWantedNumbers(self::CART));

        $subscription = ['event_name' => self::CART, 'status' => 1, 'metadata' => '{}', 'verification_token' => 'test'];
        $this->insert('async_event_subscriber', $subscription + ['recipient_url' => "workflow:$id:wait:" . self::CART]);
        self::assertEqualsCanonicalizing([4, 17], $publisher->getWantedNumbers(self::CART));

        $this->insert('async_event_subscriber', $subscription + ['recipient_url' => 'https://example.org/hook']);
        self::assertEqualsCanonicalizing([4, 17], $publisher->getWantedNumbers(self::CART));
        self::assertTrue(WorkflowSuppression::scope(fn () => $publisher->isUsed(self::CART)));
    }

    public function testSuppressedImportsOnlyUseTheDigestOfAnActiveStart(): void
    {
        $publisher = Bootstrap::getObjectManager()->get(EventPublisher::class);
        $listening = static fn (): bool => WorkflowSuppression::scope(fn () => $publisher->isUsed(self::CART));
        $id = $this->workflow(self::CART, ['hours' => 12]);
        self::assertTrue($publisher->isUsed(self::CART));
        self::assertFalse($listening());
        $this->setAggregation($id, '{"aggregate_suppressed_events": true}');
        self::assertTrue($listening());
        $this->setAggregation($id, null);
        self::assertFalse($listening());
        $this->resource->getConnection()->update(
            $this->resource->getTableName('mageos_workflow'),
            ['definition' => 'invalid legacy value'],
            ['workflow_id = ?' => $id]
        );
        self::assertSame([4], $publisher->getWantedNumbers(self::CART));
    }

    private function setAggregation(int $id, ?string $aggregation): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName('mageos_workflow'),
            ['aggregation' => $aggregation],
            ['workflow_id = ?' => $id]
        );
    }

    public function testOnlyLooksAtWhatGotThatOldSinceTheLastTime(): void
    {
        $this->workflow(self::CART, ['hours' => 3]);
        $this->detect();
        $this->timePasses(self::CART, 600);
        $old = $this->cart('9 hours');
        $new = $this->cart('182 minutes');

        $connection = $this->resource->getConnection();
        $profiler = $connection->getProfiler();
        $wasEnabled = $profiler->getEnabled();
        $profiler->clear()->setEnabled(true);
        $this->detect();
        $profiler->setEnabled($wasEnabled);

        $this->assertSame([[$new, 3]], $this->getEvents(), "Cart $old was left before the workflow existed");
        $searches = array_filter(
            $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [],
            static fn (\Zend_Db_Profiler_Query $query): bool => str_contains($query->getQuery(), 'updated_at')
        );
        $this->assertCount(1, $searches);
        $plan = $connection->fetchAll('EXPLAIN ' . reset($searches)->getQuery());
        $this->assertStringContainsString('UPDATED_AT', (string) $plan[0]['possible_keys']);
    }

    public function testNothingIsDoneWhileNobodyAsks(): void
    {
        $this->cart('5 hours');
        $this->timePasses(self::CART, 3600 * 30);
        $this->detect();
        $this->assertSame([], $this->getEvents());
        $this->assertSame([], Bootstrap::getObjectManager()->create(FlagManager::class)
            ->getFlagData(AgedRecords::getFlagCode(self::CART)));
    }

    public function testAfterALongBreakOldCartsAreLeftAlone(): void
    {
        $this->workflow(self::CART, ['hours' => 3]);
        $this->detect();
        $this->timePasses(self::CART, 86400 * 30);
        $this->cart('8 days');
        $recent = $this->cart('6 days');
        $this->detect();

        $this->assertSame([[$recent, 3]], $this->getEvents());
    }

    public function testAfterAnErrorItLooksAgain(): void
    {
        $this->workflow(self::CART, ['hours' => 3]);
        $this->detect();
        $cart = $this->cart('182 minutes');
        $this->timePasses(self::CART, 600);
        Bootstrap::getObjectManager()->create(AgedRecords::class)->publish(
            self::CART,
            3600,
            AbandonedCartDetector::FLAG_TABLE,
            'quote_id',
            static fn () => throw new \TypeError('An extension is broken'),
            static fn (): array => []
        );
        $this->assertSame([], $this->getEvents());

        $this->detect();
        $this->assertSame([[$cart, 3]], $this->getEvents());
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     * @magentoConfigFixture default/mageos_workflows/scheduler/invoice_unpaid_days 0
     */
    public function testInvoicesAfterTheDaysOfTheWorkflow(): void
    {
        $this->workflow(self::INVOICE, [], WorkflowInterface::STATUS_DISABLED);
        $month = $this->workflow(self::INVOICE, ['days' => 30]);
        $this->detect(UnpaidInvoiceDetector::class);
        $this->invoice('29 days');
        $overdue = $this->invoice('31 days');
        $this->invoice('31 days', ['state' => 2]);
        $this->timePasses(self::INVOICE, 86400 * 60);
        $this->detect(UnpaidInvoiceDetector::class);

        $this->assertSame([[$overdue, 31]], array_map(
            static fn (array $event): array => [(int) $event['entity_id'], $event['days_unpaid']],
            $this->queue->events
        ));
        $this->assertSame([$month], $this->getStarted(self::INVOICE, $this->queue->events[0]));
    }

    public function testAnUpgradeGoesOnWhereItWas(): void
    {
        $known = $this->cart('6 hours');
        $missed = $this->cart('250 minutes');
        $this->resource->getConnection()->insert($this->resource->getTableName(AbandonedCartDetector::FLAG_TABLE), [
            'quote_id' => $known, 'flagged_at' => gmdate('Y-m-d H:i:s', time() - 1200),
        ]);
        $this->workflow(self::CART);
        Bootstrap::getObjectManager()->create(KeepPublishedAges::class)->apply();
        $this->detect();

        $this->assertSame([[$missed, 4]], $this->getEvents());
    }

    private function detect(string $detector = AbandonedCartDetector::class): void
    {
        Bootstrap::getObjectManager()->create($detector)->execute();
    }

    /**
     * The last run was that long ago
     */
    private function timePasses(string $event, int $seconds): void
    {
        $flags = Bootstrap::getObjectManager()->create(FlagManager::class);
        $code = AgedRecords::getFlagCode($event);
        $flags->saveFlag($code, array_map(
            static fn (int $time): int => $time - $seconds,
            (array) $flags->getFlagData($code)
        ));
    }

    /**
     * @return array<int, array{0: int, 1: int}> cart and hours
     */
    private function getEvents(): array
    {
        return array_map(
            static fn (array $event): array => [(int) $event['entity_id'], $event['hours']],
            $this->queue->events
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return int[] workflows that start with the event
     */
    private function getStarted(string $event, array $data): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('mageos_workflow_execution');
        $connection->delete($table);
        Bootstrap::getObjectManager()->create(EventDispatcher::class)->dispatch($event, $data);

        return array_map('intval', $connection->fetchCol($connection->select()->from($table, 'workflow_id')));
    }

    /**
     * @param array<string, mixed> $config of the start
     */
    private function workflow(
        string $event,
        array $config = [],
        int $status = WorkflowInterface::STATUS_ENABLED
    ): int {
        $workflow = Bootstrap::getObjectManager()->create(WorkflowInterface::class);
        $workflow->setName('Test')->setTriggerType(WorkflowInterface::TRIGGER_TYPE_EVENT)->setTriggerRef($event)
            ->setEntityType($event === self::CART ? 'quote' : 'sales_order')->setStatus($status)
            ->setDefinition((string) json_encode(['schema' => 5, 'entry' => 'log', 'steps' => [
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Hi'], 'next' => null],
            ], 'trigger_config' => $config]));

        return (int) Bootstrap::getObjectManager()->get(WorkflowRepositoryInterface::class)->save($workflow)
            ->getWorkflowId();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function cart(string $age, array $data = []): int
    {
        return $this->insert('quote', $data + [
            'store_id' => 1, 'is_active' => 1, 'items_count' => 1, 'customer_email' => 'jane@example.com',
            'updated_at' => gmdate('Y-m-d H:i:s', strtotime('-' . $age)),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function invoice(string $age, array $data = []): int
    {
        $connection = $this->resource->getConnection();

        return $this->insert('sales_invoice', $data + [
            'order_id' => $connection->fetchOne('SELECT MAX(entity_id) FROM ' . $this->resource->getTableName('sales_order')),
            'store_id' => 1, 'state' => 1, 'increment_id' => uniqid(), 'grand_total' => 10,
            'created_at' => gmdate('Y-m-d H:i:s', strtotime('-' . $age)),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $connection = $this->resource->getConnection();
        $connection->insert($this->resource->getTableName($table), $row);

        return (int) $connection->lastInsertId();
    }
}
