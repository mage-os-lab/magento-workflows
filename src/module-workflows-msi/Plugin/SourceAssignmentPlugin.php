<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMsi\Plugin;

use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes products that are assigned to or unassigned from a source.
 *
 * Sits on every service that writes source items (di.xml) and compares the
 * assignments before and after, because most calls only change a quantity.
 */
class SourceAssignmentPlugin
{
    public const EVENT_ASSIGNED = 'inventory.source.assigned';
    public const EVENT_UNASSIGNED = 'inventory.source.unassigned';

    /**
     * Set while one service calls another one, the outer one publishes
     */
    private bool $isActive = false;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param mixed ...$arguments
     * @return mixed
     */
    public function aroundExecute(object $subject, callable $proceed, ...$arguments)
    {
        if ($this->isActive || !$this->isUsed()) {
            return $proceed(...$arguments);
        }

        $skus = $this->getSkus($arguments);
        $before = $this->getAssignments($skus);
        $this->isActive = true;
        try {
            $result = $proceed(...$arguments);
        } finally {
            $this->isActive = false;
        }
        $after = $this->getAssignments($skus);

        $this->publish(self::EVENT_ASSIGNED, array_diff_key($after, $before));
        $this->publish(self::EVENT_UNASSIGNED, array_diff_key($before, $after));
        return $result;
    }

    private function isUsed(): bool
    {
        return $this->eventPublisher->isUsed(self::EVENT_ASSIGNED)
            || $this->eventPublisher->isUsed(self::EVENT_UNASSIGNED);
    }

    /**
     * The first list a service gets: SKUs, or source items with a SKU
     *
     * @param array<int|string, mixed> $arguments
     * @return string[]
     */
    private function getSkus(array $arguments): array
    {
        foreach ($arguments as $argument) {
            if (is_array($argument)) {
                return array_values(array_unique(array_map(
                    static fn (mixed $item): string => (string) (is_object($item) ? $item->getSku() : $item),
                    $argument
                )));
            }
        }
        return [];
    }

    /**
     * @param string[] $skus
     * @return array<string, array<string, mixed>>
     */
    private function getAssignments(array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(
                    ['item' => $this->resourceConnection->getTableName('inventory_source_item')],
                    ['sku', 'source_code', 'quantity']
                )
                ->join(
                    ['product' => $this->resourceConnection->getTableName('catalog_product_entity')],
                    'product.sku = item.sku',
                    ['entity_id']
                )
                ->join(
                    ['source' => $this->resourceConnection->getTableName('inventory_source')],
                    'source.source_code = item.source_code',
                    ['source_name' => 'name']
                )
                ->where('item.sku IN (?)', $skus)
        );
        $assignments = [];
        foreach ($rows as $row) {
            $assignments[$row['entity_id'] . ':' . $row['source_code']] = $row;
        }
        return $assignments;
    }

    /**
     * @param array<string, array<string, mixed>> $assignments
     */
    private function publish(string $eventName, array $assignments): void
    {
        foreach ($assignments as $assignment) {
            $this->eventPublisher->publishSafely($eventName, static fn (): array => [
                'entity_id' => (int) $assignment['entity_id'],
                'sku' => (string) $assignment['sku'],
                'source_code' => (string) $assignment['source_code'],
                'source_name' => (string) $assignment['source_name'],
                'source_qty' => (float) $assignment['quantity'],
                'store_id' => 0,
            ]);
        }
    }
}
