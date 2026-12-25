<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model\Relation\Resolver;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsSales\Model\Relation\Resolver\OrderOrdersByEmail;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class OrderOrdersByEmailTest extends TestCase
{
    private AdapterInterface $db;

    protected function setUp(): void
    {
        $this->db = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection('sales');
    }

    public function testFindsTheOthersNewestFirstWithoutLoadingThem(): void
    {
        $older = $this->addOrder('guest@example.com', '2026-01-01 00:00:00');
        $newer = $this->addOrder('Guest@example.com', '2026-03-01 00:00:00', 'complete');
        $between = $this->addOrder('guest@example.com', '2026-02-01 00:00:00');
        $this->addOrder('guest@example.com', '2026-04-01 00:00:00', 'canceled');
        $this->addOrder('other-guest@example.com', '2026-04-01 00:00:00');
        $current = $this->addOrder('guest@example.com', '2026-05-01 00:00:00');

        $this->assertSame([$newer, $between, $older], $this->resolve(' guest@example.com', $current));
        $this->assertSame([$current, $newer, $between, $older], $this->resolve('guest@example.com', 0));
        $this->assertSame([], $this->resolve(' ', $current));
    }

    public function testTheEmailHasAnIndex(): void
    {
        $indexes = $this->db->getIndexList($this->db->getTableName('sales_order'));

        $this->assertContains(['customer_email'], array_column($indexes, 'COLUMNS_LIST'));
    }

    /**
     * @return int[]
     */
    private function resolve(string $email, int $orderId): array
    {
        $profiler = $this->db->getProfiler();
        $wasEnabled = $profiler->getEnabled();
        $profiler->setEnabled(true);
        $before = count($profiler->getQueryProfiles() ?: []);
        $ids = Bootstrap::getObjectManager()->create(OrderOrdersByEmail::class)
            ->resolveIds(new DataObject(['customer_email' => $email, 'entity_id' => $orderId]), null);
        $this->assertLessThanOrEqual(1, count($profiler->getQueryProfiles() ?: []) - $before);
        $profiler->setEnabled($wasEnabled);

        return $ids;
    }

    private function addOrder(string $email, string $createdAt, string $state = 'new'): int
    {
        $this->db->insert($this->db->getTableName('sales_order'), [
            'customer_email' => $email, 'created_at' => $createdAt, 'state' => $state, 'status' => $state,
        ]);

        return (int) $this->db->lastInsertId();
    }
}
