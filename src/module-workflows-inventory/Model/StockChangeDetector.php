<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Compares the stock index with the last run every minute and publishes what
 * changed. Orders, imports and integrations write stock without saving a
 * product, so there is no event for all of them.
 *
 * Reads the index and not the quantity on hand, so "out of stock" is what the
 * storefront shows, with multi source inventory for every stock. That one only
 * takes an order off the quantity when it ships, so its reservations are
 * subtracted here. Does nothing while no enabled workflow uses one of the triggers.
 */
class StockChangeDetector
{
    public const EVENT_QUANTITY_CHANGED = 'inventory.quantity_changed';
    public const EVENT_THRESHOLD_CROSSED = 'inventory.stock_threshold_crossed';
    public const EVENT_OUT_OF_STOCK = 'inventory.out_of_stock';
    public const EVENT_BACK_IN_STOCK = 'inventory.back_in_stock';

    public const STATE_TABLE = 'mageos_workflow_stock_state';
    private const DEFAULT_STOCK_ID = 1;
    private const BATCH_SIZE = 500;
    private const MAX_BATCHES = 20;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EventPublisher $eventPublisher,
        private readonly StockChangeOrigin $origin,
        private readonly ModuleManager $moduleManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $events = array_filter([
            self::EVENT_QUANTITY_CHANGED,
            self::EVENT_THRESHOLD_CROSSED,
            self::EVENT_OUT_OF_STOCK,
            self::EVENT_BACK_IN_STOCK,
        ], $this->eventPublisher->isUsed(...));

        if ($events === []) {
            // Outdated once a workflow is enabled again
            $connection->delete($this->resourceConnection->getTableName(self::STATE_TABLE));
            return;
        }

        foreach ($this->getStocks() as $stockId => $stockName) {
            try {
                $this->rememberNewProducts($stockId);
                $this->publishChanges($stockId, $stockName, $events);
            } catch (\Throwable $e) {
                $this->logger->error(
                    sprintf('Stock changes of "%s" could not be read: %s', $stockName, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * @return array<int, string> stock ID => name
     */
    private function getStocks(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $stocks = [];
        $table = $this->resourceConnection->getTableName('inventory_stock');
        if ($connection->isTableExists($table)) {
            foreach ($connection->fetchPairs($connection->select()->from($table, ['stock_id', 'name'])) as $id => $name) {
                if ((int) $id === self::DEFAULT_STOCK_ID || $connection->isTableExists($this->getIndexTable((int) $id))) {
                    $stocks[(int) $id] = (string) $name;
                }
            }
        }
        return $stocks ?: [self::DEFAULT_STOCK_ID => 'Default Stock'];
    }

    private function getIndexTable(int $stockId): string
    {
        return $this->resourceConnection->getTableName(
            $stockId === self::DEFAULT_STOCK_ID ? 'cataloginventory_stock_status' : 'inventory_stock_' . $stockId
        );
    }

    /**
     * Current stock: product_id, sku, qty, is_in_stock
     *
     * @return \Magento\Framework\DB\Select
     */
    private function selectStock(int $stockId)
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()->from(
            ['product' => $this->resourceConnection->getTableName('catalog_product_entity')],
            ['product_id' => 'entity_id', 'sku']
        );
        if ($stockId === self::DEFAULT_STOCK_ID) {
            $select->join(
                ['stock' => $this->getIndexTable($stockId)],
                'stock.product_id = product.entity_id AND stock.stock_id = 1 AND stock.website_id = 0',
                ['is_in_stock' => 'stock_status']
            );
            $qty = 'stock.qty';
        } else {
            $select->join(
                ['stock' => $this->getIndexTable($stockId)],
                'stock.sku = product.sku',
                ['is_in_stock' => 'is_salable']
            );
            $qty = 'stock.quantity';
        }
        if ($this->moduleManager->isEnabled('Magento_InventoryReservations')) {
            $reserved = $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('inventory_reservation'),
                    ['sku', 'quantity' => new Expression('SUM(quantity)')]
                )
                ->where('stock_id = ?', $stockId)
                ->group('sku');
            $select->joinLeft(['reserved' => $reserved], 'reserved.sku = product.sku', []);
            $qty .= ' + COALESCE(reserved.quantity, 0)';
        }

        return $select->columns(['qty' => new Expression($qty)]);
    }

    private function rememberNewProducts(int $stockId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $stateTable = $this->resourceConnection->getTableName(self::STATE_TABLE);
        $new = $connection->select()
            ->from(
                ['current' => $this->selectStock($stockId)],
                ['product_id', 'stock_id' => new Expression((string) $stockId), 'qty', 'is_in_stock']
            )
            ->joinLeft(
                ['state' => $stateTable],
                'state.product_id = current.product_id AND state.stock_id = ' . $stockId,
                []
            )
            ->where('state.product_id IS NULL');

        $connection->query($connection->insertFromSelect(
            $new,
            $stateTable,
            ['product_id', 'stock_id', 'qty', 'is_in_stock'],
            AdapterInterface::INSERT_IGNORE
        ));
    }

    /**
     * @param string[] $events the used ones
     */
    private function publishChanges(int $stockId, string $stockName, array $events): void
    {
        $connection = $this->resourceConnection->getConnection();
        $stateTable = $this->resourceConnection->getTableName(self::STATE_TABLE);
        $changed = $connection->select()
            ->from(['current' => $this->selectStock($stockId)])
            ->join(
                ['state' => $stateTable],
                'state.product_id = current.product_id AND state.stock_id = ' . $stockId,
                ['previous_qty' => 'qty', 'was_in_stock' => 'is_in_stock', 'changed_by']
            )
            ->where('state.qty <> current.qty OR state.is_in_stock <> current.is_in_stock')
            ->limit(self::BATCH_SIZE);

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = $connection->fetchAll($changed);
            if ($rows === []) {
                return;
            }
            // The events go out with the commit, so a change is never published twice
            $connection->beginTransaction();
            try {
                $connection->insertOnDuplicate($stateTable, array_map(static fn (array $row): array => [
                    'product_id' => $row['product_id'],
                    'stock_id' => $stockId,
                    'qty' => $row['qty'],
                    'is_in_stock' => $row['is_in_stock'],
                    'changed_by' => null,
                ], $rows), ['qty', 'is_in_stock', 'changed_by']);
                $this->publish($rows, $stockName, $events);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $used
     */
    private function publish(array $rows, string $stockName, array $used): void
    {
        $thresholds = in_array(self::EVENT_THRESHOLD_CROSSED, $used, true)
            ? $this->eventPublisher->getWantedNumbers(self::EVENT_THRESHOLD_CROSSED)
            : [];
        $changes = [];
        foreach ($rows as $row) {
            foreach ($this->getEvents($row, $stockName, $thresholds) as [$event, $data]) {
                if (in_array($event, $used, true)) {
                    $changes[(string) $row['changed_by']][$event][] = $data;
                }
            }
        }
        foreach ($changes as $changedBy => $events) {
            $this->origin->follow((string) $changedBy, function () use ($events): void {
                foreach ($events as $event => $records) {
                    $this->eventPublisher->publishAll($event, $records);
                }
            });
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param int[] $thresholds that workflows ask for
     * @return array<int, array{0: string, 1: array<string, mixed>}> events and their data
     */
    private function getEvents(array $row, string $stockName, array $thresholds): array
    {
        $qty = (float) $row['qty'];
        $previousQty = (float) $row['previous_qty'];
        $data = [
            'entity_id' => (int) $row['product_id'],
            'sku' => $row['sku'],
            'qty' => $qty,
            'previous_qty' => $previousQty,
            'stock_name' => $stockName,
            'store_id' => 0,
        ];

        $events = [];
        if ($qty !== $previousQty) {
            $events[] = [self::EVENT_QUANTITY_CHANGED, $data + ['qty_change' => round($qty - $previousQty, 4)]];
        }
        foreach ($thresholds as $threshold) {
            if ($previousQty > $threshold && $qty <= $threshold) {
                $events[] = [self::EVENT_THRESHOLD_CROSSED, $data + ['threshold' => $threshold]];
            }
        }
        if ((bool) $row['is_in_stock'] !== (bool) $row['was_in_stock']) {
            $events[] = [$row['is_in_stock'] ? self::EVENT_BACK_IN_STOCK : self::EVENT_OUT_OF_STOCK, $data];
        }
        return $events;
    }
}
