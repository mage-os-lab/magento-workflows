<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Hydrator;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Model\Rule\GuestAggregateProviderInterface;

/**
 * Conditions on the orders of a customer, without canceled ones. Without orders there is no last
 * one, so conditions on its date only match "is not". The orders of a guest are those with the same
 * email address.
 */
class CustomerAggregateProvider implements GuestAggregateProviderInterface
{
    /**
     * Labels and help are raw strings, the condition translates them
     */
    private const ATTRIBUTE_METADATA = [
        'orders_count' => [
            'label' => 'Number of Orders So Far',
            'input_type' => 'numeric',
            'help' => 'With the newest, without canceled ones. Guests are recognized by their email address.',
        ],
        'lifetime_sales' => [
            'label' => 'Total Spent',
            'input_type' => 'numeric',
            'help' => 'All orders of the customer together, without canceled ones.',
        ],
        'avg_order_value' => ['label' => 'Average Order Value', 'input_type' => 'numeric'],
        'last_order_at' => ['label' => 'Last Order', 'input_type' => 'date'],
        'days_since_last_order' => ['label' => 'Days Since Last Order', 'input_type' => 'numeric'],
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        return self::ATTRIBUTE_METADATA;
    }

    /**
     * @return array{orders_count: int, lifetime_sales: float, avg_order_value: float,
     *               last_order_at?: string, days_since_last_order?: int}
     */
    public function getAggregates(int $customerId): array
    {
        return $this->load('customer_id = ?', $customerId);
    }

    /**
     * @return array{orders_count: int, lifetime_sales: float, avg_order_value: float,
     *               last_order_at?: string, days_since_last_order?: int}
     */
    public function getGuestAggregates(string $email, int $storeId): array
    {
        return $this->load('customer_email = ?', $email);
    }

    /**
     * @return array{orders_count: int, lifetime_sales: float, avg_order_value: float,
     *               last_order_at?: string, days_since_last_order?: int}
     */
    private function load(string $condition, int|string $value): array
    {
        $connection = $this->resourceConnection->getConnection('sales');
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('sales_order', 'sales'),
                [
                    'orders_count' => new \Zend_Db_Expr('COUNT(*)'),
                    'lifetime_sales' => new \Zend_Db_Expr('COALESCE(SUM(base_grand_total), 0)'),
                    'last_order_at' => new \Zend_Db_Expr('MAX(created_at)'),
                ]
            )
            ->where($condition, $value)
            ->where('state <> ?', Order::STATE_CANCELED);
        $row = $connection->fetchRow($select) ?: [];

        $ordersCount = (int)($row['orders_count'] ?? 0);
        $lifetimeSales = (float)($row['lifetime_sales'] ?? 0);
        $aggregates = [
            'orders_count' => $ordersCount,
            'lifetime_sales' => $lifetimeSales,
            'avg_order_value' => $ordersCount > 0 ? $lifetimeSales / $ordersCount : 0.0,
        ];

        $lastOrderAt = $row['last_order_at'] ?? null;
        if ($ordersCount > 0 && is_string($lastOrderAt) && $lastOrderAt !== '') {
            $aggregates['last_order_at'] = $lastOrderAt;
            $lastTimestamp = strtotime($lastOrderAt . ' UTC');
            if ($lastTimestamp !== false) {
                $aggregates['days_since_last_order'] = max(0, (int)floor((time() - $lastTimestamp) / 86400));
            }
        }
        return $aggregates;
    }
}
