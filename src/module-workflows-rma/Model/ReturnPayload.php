<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * The data of a return with the names behind its IDs and the returned items.
 * Workflows run on the order, the data is under {{ trigger.return... }}.
 */
class ReturnPayload
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function build(int $returnId): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $return = $connection->fetchRow(
            $connection->select()
                ->from(['rma' => $this->getTable('rma_entity')], [
                    'entity_id', 'increment_id', 'order_id', 'customer_id', 'store_id',
                    'customer_email', 'customer_name', 'created_at',
                ])
                ->joinLeft(
                    ['status' => $this->getTable('rma_status')],
                    'status.entity_id = rma.status_id',
                    ['status' => 'label', 'status_code' => 'code']
                )
                ->joinLeft(
                    ['reason' => $this->getTable('rma_reason')],
                    'reason.entity_id = rma.reason_id',
                    ['reason' => 'label', 'reason_code' => 'code']
                )
                ->joinLeft(
                    ['resolution' => $this->getTable('rma_resolution_type')],
                    'resolution.entity_id = rma.resolution_type_id',
                    ['resolution' => 'label', 'resolution_code' => 'code']
                )
                ->where('rma.entity_id = ?', $returnId)
        );
        if (!$return) {
            return null;
        }

        $return['items'] = $this->getItems([$returnId])[$returnId] ?? [];
        return $return;
    }

    public function getNewestId(int $orderId): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $returnId = $connection->fetchOne(
            $connection->select()
                ->from($this->getTable('rma_entity'), ['entity_id'])
                ->where('order_id = ?', $orderId)
                ->order('entity_id DESC')
                ->limit(1)
        );
        return $returnId ? (int) $returnId : null;
    }

    /**
     * @param int[] $returnIds
     * @return array<int, array<int, array<string, mixed>>> return ID => items
     */
    public function getItems(array $returnIds): array
    {
        if ($returnIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    ['item' => $this->getTable('rma_item')],
                    ['rma_id', 'qty_requested', 'qty_approved', 'qty_returned']
                )
                ->join(
                    ['order_item' => $this->getTable('sales_order_item')],
                    'order_item.item_id = item.order_item_id',
                    ['sku', 'name']
                )
                ->where('item.rma_id IN (?)', $returnIds)
                ->order('item.entity_id')
        );
        $items = [];
        foreach ($rows as $row) {
            $returnId = (int) $row['rma_id'];
            unset($row['rma_id']);
            $items[$returnId][] = $row;
        }
        return $items;
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
