<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

/**
 * Publishes quote.abandoned for carts with products and an email address that nobody touched for a number
 * of hours, once per cart and number.
 */
class AbandonedCartDetector
{
    public const EVENT_NAME = 'quote.abandoned';
    public const FLAG_TABLE = 'mageos_workflow_abandoned_flag';

    /** After a break of the cron: nobody wants to hear about a cart from last month */
    private const MAX_DAYS = 7;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly AgedRecords $agedRecords
    ) {
    }

    public function execute(): void
    {
        $this->agedRecords->publish(
            self::EVENT_NAME,
            3600,
            self::FLAG_TABLE,
            'quote_id',
            $this->getCarts(...),
            static fn (array $cart, int $hours): array => [
                'entity_id' => (int) $cart['entity_id'],
                'quote_id' => (int) $cart['entity_id'],
                'customer_email' => $cart['customer_email'],
                'store_id' => (int) $cart['store_id'],
                'updated_at' => $cart['updated_at'],
                'hours' => $hours,
            ]
        );
    }

    private function getCarts(string $from, string $to): Select
    {
        $connection = $this->resourceConnection->getConnection();
        $oldest = gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') - self::MAX_DAYS * 86400);

        return $connection->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('quote')],
                ['entity_id', 'customer_email', 'store_id', 'updated_at']
            )
            // All of them, but the index with the time begins with the store
            ->where('main.store_id IN (?)', $connection->fetchCol(
                $connection->select()->from($this->resourceConnection->getTableName('store'), 'store_id')
            ))
            ->where('main.updated_at >= ?', max($from, $oldest))
            ->where('main.updated_at < ?', $to)
            ->where('main.is_active = ?', 1)
            ->where('main.items_count > ?', 0)
            ->where('main.customer_email <> ?', '');
    }
}
