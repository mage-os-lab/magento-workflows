<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Api\ChecksStartInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;

/**
 * Carts that can be abandoned: with products and an email address, not ordered
 * yet. Others are only offered when there is none, and say why it wouldn't start.
 */
class CartRecords extends AbstractTriggerRecords implements ChecksStartInterface
{
    /**
     * @inheritDoc
     */
    public function search(string $query, int $limit): array
    {
        $open = $this->getSelect()
            ->where('main.is_active = 1')
            ->where('main.items_count > 0')
            ->where('main.customer_email <> ?', '');

        return $this->find($open, $query, $limit) ?: parent::search($query, $limit);
    }

    /**
     * @inheritDoc
     */
    public function getObstacle(int $entityId): ?string
    {
        $row = $this->getConnection()->fetchRow($this->getSelect()->where('main.entity_id = ?', $entityId));

        return match (true) {
            !$row => null,
            !$row['is_active'] => (string) __('This cart was already ordered.'),
            !$row['items_count'] => (string) __('This cart is empty.'),
            !$row['customer_email'] => (string) __('There is no email address in this cart.'),
            default => null,
        };
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('quote', 'checkout')],
                ['entity_id', 'is_active', 'items_count', 'items_qty', 'customer_email', 'updated_at']
            )
            ->order('main.entity_id DESC');
    }

    public function getRecordType(): string
    {
        return 'quote';
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getHint(array $row): string
    {
        return (string) match (true) {
            !$row['is_active'] => __('Already ordered'),
            !$row['items_count'] => __('Empty cart'),
            !$row['customer_email'] => __('Without an email address'),
            (float) $row['items_qty'] === 1.0 => __('1 item, last change %1', $this->formatDate($row['updated_at'])),
            default => __(
                '%1 items, last change %2',
                (float) $row['items_qty'],
                $this->formatDate($row['updated_at'])
            ),
        };
    }

    protected function getPayload(array $row): array
    {
        return [];
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection('checkout');
    }
}
