<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use PHPUnit\Framework\TestCase;

/**
 * What the test of a workflow offers for each trigger of an order or cart
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class TriggerRecordsTest extends TestCase
{
    public function testCheckingOneOrOneHundredUnavailableOrdersUsesTheSameNumberOfQueries(): void
    {
        $pool = Bootstrap::getObjectManager()->get(TriggerRecordsPool::class);
        $base = ['store_id' => 1, 'state' => 'new'];
        $open = $this->insert('sales_order', ['increment_id' => 'other'] + $base);
        $this->insert('sales_invoice', ['order_id' => $open, 'increment_id' => 'INV1', 'state' => 1]);
        $rows = [];
        for ($i = 1; $i <= 100; ++$i) {
            $rows[] = ['increment_id' => 'PAGE' . $i, 'state' => 'canceled', 'is_virtual' => 1] + $base;
        }
        $this->getConnection()->insertMultiple('sales_order', $rows);

        $profiler = $this->getConnection()->getProfiler();
        $wasEnabled = $profiler->getEnabled();
        try {
            foreach ([
                'sales.order.shipped' => 'This order was canceled.',
                'sales.invoice.unpaid' => 'This order has no invoice that still has to be paid.',
            ] as $event => $reason) {
                // Warm the same shop formatting and table metadata for both pages.
                $pool->search('sales_order', $event, '#PAGE', 1);
                $counts = [];
                foreach ([1, 100] as $limit) {
                    $profiler->clear()->setEnabled(true);
                    $page = $pool->search('sales_order', $event, '#PAGE', $limit);
                    $counts[] = $profiler->getTotalNumQueries(\Zend_Db_Profiler::SELECT);
                    $this->assertSame(array_fill(0, $limit, $reason), array_column($page, 'hint'));
                }
                $this->assertGreaterThan(0, $counts[0]);
                $this->assertSame($counts[0], $counts[1], $event);
            }
        } finally {
            $profiler->clear()->setEnabled($wasEnabled);
        }
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testDocumentsOfAnOrderComeWithTheirData(): void
    {
        $orderId = $this->getOrderId();
        // Nothing to offer yet, so any order will do
        $this->assertSame([null], array_column($this->search('sales.invoice.created'), 'payload'));

        $yesterday = gmdate('Y-m-d H:i:s', time() - 90000);
        $document = ['order_id' => $orderId, 'grand_total' => 12.5, 'order_currency_code' => 'USD'];
        $this->insert('sales_invoice', $document + ['increment_id' => 'I1', 'state' => 2]);
        $this->insert('sales_invoice', $document + ['increment_id' => 'I2', 'state' => 1, 'created_at' => $yesterday]);
        $this->insert('sales_creditmemo', $document + ['increment_id' => 'C1']);
        $shipmentId = $this->insert('sales_shipment', [
            'order_id' => $orderId, 'increment_id' => 'S1', 'total_qty' => 2,
        ]);
        $this->insert('sales_shipment_track', [
            'parent_id' => $shipmentId, 'order_id' => $orderId, 'track_number' => 'T1', 'title' => 'DHL',
            'carrier_code' => 'dhl',
        ]);

        $created = $this->search('sales.invoice.created');
        $this->assertSame(['I2', 'I1'], array_column(array_column(
            array_column($created, 'payload'),
            'invoice'
        ), 'increment_id'));
        $this->assertSame([$orderId, $orderId], array_column($created, 'id'));
        $this->assertStringStartsWith('#100000001', $created[0]['label']);
        $this->assertSame('Invoice #I2, $12.50', $created[0]['hint']);
        $this->assertSame(['Invoice #I1, $12.50'], $this->getHints('sales.invoice.paid'));
        $unpaid = $this->search('sales.invoice.unpaid');
        $this->assertSame(['I2', 1], [
            $unpaid[0]['payload']['invoice']['increment_id'], $unpaid[0]['payload']['invoice']['days_unpaid'],
        ]);
        $this->assertSame(['Credit memo #C1, $12.50'], $this->getHints('sales.creditmemo.created'));
        $this->assertSame('S1', $this->search('sales.shipment.created')[0]['payload']['shipment']['increment_id']);
        $this->assertEquals(
            ['track_number' => 'T1', 'carrier_code' => 'dhl', 'title' => 'DHL', 'shipment_increment_id' => 'S1'],
            $this->search('sales.shipment.tracking_added')[0]['payload']
        );

        // By the number of the document or of the order
        $this->assertCount(1, $this->search('sales.invoice.created', '#I2'));
        $this->assertCount(2, $this->search('sales.invoice.created', '100000001'));
        $this->assertSame([], $this->search('sales.invoice.created', 'I9'));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testCommentsAndStatusChanges(): void
    {
        $orderId = $this->getOrderId();
        $this->getConnection()->delete('sales_order_status_history');
        foreach ([['pending', null], ['pending', '<!-- mageos:1 -->'], ['processing', 'Ring <b>twice</b>']] as $row) {
            $this->insert('sales_order_status_history', [
                'parent_id' => $orderId, 'status' => $row[0], 'comment' => $row[1], 'entity_name' => 'order',
            ]);
        }

        $change = $this->search('sales.order.status_changed')[0];
        $this->assertSame('Processing, before: Pending', $change['hint']);
        $this->assertEquals(['from_status' => 'pending', 'to_status' => 'processing'], $change['payload']);
        $comment = $this->search('sales.order.comment_added')[0];
        $this->assertSame('Ring twice', $comment['hint']);
        $this->assertSame('Ring <b>twice</b>', $comment['payload']['comment']);
    }

    /**
     * @magentoDataFixture Magento/Checkout/_files/active_quote.php
     */
    public function testOnlyCartsThatCanBeAbandonedAreOffered(): void
    {
        $connection = $this->getConnection();
        $cart = ['store_id' => 1, 'items_count' => 1, 'items_qty' => 3, 'customer_email' => 'ben@example.com'];
        $ordered = $this->insert('quote', ['is_active' => 0] + $cart);
        $this->assertSame('Already ordered', array_column($this->search('quote.abandoned'), 'hint', 'id')[$ordered]);

        $open = $this->insert('quote', ['is_active' => 1] + $cart);
        $this->insert('quote', ['is_active' => 1, 'items_count' => 0] + $cart);
        $this->insert('quote', ['is_active' => 1, 'customer_email' => null] + $cart);

        $pool = Bootstrap::getObjectManager()->get(TriggerRecordsPool::class);
        $this->assertSame('This cart was already ordered.', $pool->getObstacle('quote.abandoned', $ordered));
        $this->assertNull($pool->getObstacle('quote.abandoned', $open));

        $found = $this->search('quote.abandoned');
        $this->assertSame([$open], array_column($found, 'id'));
        $this->assertStringStartsWith('3 items, last change', $found[0]['hint']);
        $this->assertSame([$open], array_column($this->search('quote.abandoned', 'ben@'), 'id'));

        $connection->update('quote', ['items_qty' => 1], ['entity_id = ?' => $open]);
        $this->assertStringStartsWith('1 item, last change', $this->search('quote.abandoned')[0]['hint']);

        $connection->update('quote', ['is_active' => 0], ['entity_id = ?' => $open]);
        $this->assertSame(
            ['Empty cart', 'Already ordered', 'Already ordered'],
            array_column($this->search('quote.abandoned', 'ben@'), 'hint')
        );
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testATestSaysWhenAnOrderCannotStartIt(): void
    {
        $pool = Bootstrap::getObjectManager()->get(TriggerRecordsPool::class);
        $orderId = $this->getOrderId();
        $isObstacle = static fn (string $event): bool => $pool->getObstacle($event, $orderId) !== null;

        $this->assertTrue($isObstacle('sales.invoice.unpaid'));
        $invoice = $this->insert('sales_invoice', ['order_id' => $orderId, 'increment_id' => 'I1', 'state' => 1]);
        $this->assertFalse($isObstacle('sales.invoice.unpaid'));
        $this->getConnection()->update('sales_invoice', ['state' => 2], ['entity_id = ?' => $invoice]);
        $this->assertSame(
            'This order has no invoice that still has to be paid.',
            $pool->getObstacle('sales.invoice.unpaid', $orderId)
        );
        $this->assertFalse($isObstacle('sales.invoice.paid'), 'The next invoice can still be paid');

        $this->assertFalse($isObstacle('sales.order.paid') || $isObstacle('sales.order.shipped'));
        $this->getConnection()->update('sales_order', ['is_virtual' => 1], ['entity_id = ?' => $orderId]);
        $this->assertSame('There is nothing to ship in this order.', $pool->getObstacle('sales.order.shipped', $orderId));
        $this->assertFalse($isObstacle('sales.order.paid'));
        $this->assertSame([$orderId], array_column($this->search('sales.order.paid'), 'id'));

        $this->getConnection()->update('sales_order', ['state' => 'canceled'], ['entity_id = ?' => $orderId]);
        $this->assertSame('This order was canceled.', $pool->getObstacle('sales.order.paid', $orderId));

        // Another order can start it, so the list doesn't offer this one, but the search says why
        $other = $this->insert('sales_order', ['increment_id' => 'open-1', 'state' => 'new', 'store_id' => 1]);
        $this->assertSame([$other], array_column($this->search('sales.order.paid'), 'id'));
        $this->assertSame(
            [[$orderId, 'This order was canceled.']],
            array_map(
                static fn (array $item): array => [$item['id'], $item['hint']],
                $this->search('sales.order.paid', '100000001')
            )
        );
        $this->assertSame([], $this->search('sales.order.paid', 'unknown'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function search(string $event, string $query = ''): array
    {
        return Bootstrap::getObjectManager()->get(TriggerRecordsPool::class)
            ->search($event === 'quote.abandoned' ? 'quote' : 'sales_order', $event, $query);
    }

    /**
     * @return string[]
     */
    private function getHints(string $event): array
    {
        return array_column($this->search($event), 'hint');
    }

    private function getOrderId(): int
    {
        return (int) Bootstrap::getObjectManager()->create(Order::class)->loadByIncrementId('100000001')->getId();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->getConnection()->insert($table, $row);
        return (int) $this->getConnection()->lastInsertId($table);
    }

    private function getConnection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }
}
