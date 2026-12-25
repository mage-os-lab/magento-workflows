<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Search;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\WorkflowsCustomer\Model\Search\CustomerSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Customers by their orders
 *
 * @magentoDbIsolation enabled
 */
class CustomerSourceTest extends TestCase
{
    private AdapterInterface $db;

    private RecordSearch $search;

    private CustomerSource $source;

    protected function setUp(): void
    {
        $this->db = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        $this->search = Bootstrap::getObjectManager()->get(RecordSearch::class);
        $this->source = Bootstrap::getObjectManager()->get(CustomerSource::class);
        foreach ([
            'none' => [],
            'canceled' => [['canceled', 500, '2026-03-01 12:00:00']],
            'one' => [['new', 100, '2026-01-01 12:00:00']],
            'two' => [
                ['complete', 30, '2026-01-01 12:00:00'],
                ['closed', 20, '2026-02-01 12:00:00'],
                ['canceled', 900, '2026-03-01 12:00:00'],
            ],
        ] as $name => $orders) {
            $this->db->insert($this->db->getTableName('customer_entity'), [
                'email' => $name . '@source.test', 'firstname' => $name, 'website_id' => 1, 'store_id' => 1,
            ]);
            $customerId = $this->db->lastInsertId();
            foreach ($orders as [$state, $total, $date]) {
                $this->db->insert($this->db->getTableName('sales_order'), [
                    'customer_id' => $customerId, 'state' => $state, 'base_grand_total' => $total, 'created_at' => $date,
                ]);
            }
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('conditions')]
    public function testFindsCustomersByTheirOrders(string $field, string $operator, string $value, array $expected): void
    {
        self::assertSame($expected, $this->find($field, $operator, $value));
    }

    /**
     * @return array<string, array{string, string, string, string[]}>
     */
    public static function conditions(): array
    {
        return [
            'no order' => ['orders_count', '==', '0', ['none', 'canceled']],
            'at least one' => ['orders_count', '>=', '1', ['one', 'two']],
            'not two' => ['orders_count', '!=', '2', ['none', 'canceled', 'one']],
            'spent little' => ['lifetime_sales', '<', '60', ['none', 'canceled', 'two']],
            'spent much' => ['lifetime_sales', '>', '60', ['one']],
            'ordered last month' => ['last_order_at', '>=', '2026-02-01', ['two']],
            'long ago' => ['last_order_at', '<', '2026-02-01', ['one']],
            'never' => ['last_order_at', 'empty', '', ['none', 'canceled']],
        ];
    }

    public function testTheResultHasTheNumbersToo(): void
    {
        $found = $this->search->find($this->source, $this->getConditions('email', '{}', '@source.test'), 'lifetime_sales');

        self::assertSame(['one', 'two'], array_slice(array_column($found, 'firstname'), 0, 2));
        self::assertEquals([1, 2, 0, 0], array_column($found, 'orders_count'));
        self::assertEquals([100, 50, 0, 0], array_column($found, 'lifetime_sales'));
    }

    /**
     * Asking for the orders of each customer took 10 seconds with 100,000 of them
     */
    public function testCountsTheOrdersOfAllCustomersAtOnce(): void
    {
        $sql = (string) $this->search->createSelect($this->source, $this->getConditions('orders_count', '>', '1'));

        self::assertStringContainsString('GROUP BY', $sql);
        self::assertStringNotContainsString('orders.customer_id = main.entity_id', $sql);
    }

    /**
     * @return string[]
     */
    private function find(string $field, string $operator, string $value): array
    {
        $names = array_column(
            $this->search->find($this->source, $this->getConditions($field, $operator, $value), 'entity_id', false, 1000),
            'email',
            'firstname'
        );

        return array_keys(array_filter($names, static fn (string $email): bool => str_ends_with($email, '@source.test')));
    }

    private function getConditions(string $field, string $operator, string $value): string
    {
        return (string) json_encode(['conditions' => [
            ['attribute' => $field, 'operator' => $operator, 'value' => $value],
        ]]);
    }
}
