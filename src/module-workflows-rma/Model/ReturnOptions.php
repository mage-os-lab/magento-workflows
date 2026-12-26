<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * The statuses, reasons and resolutions of this shop, by their code
 */
class ReturnOptions
{
    /** @var array<string, array<int, array{value: string, label: string}>> */
    private array $options = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getStatuses(): array
    {
        return $this->load('rma_status');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getReasons(): array
    {
        return $this->load('rma_reason');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getResolutions(): array
    {
        return $this->load('rma_resolution_type');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function load(string $table): array
    {
        if (!isset($this->options[$table])) {
            $connection = $this->resourceConnection->getConnection();
            $rows = $connection->fetchPairs(
                $connection->select()
                    ->from($this->resourceConnection->getTableName($table), ['code', 'label'])
                    ->order(['sort_order', 'entity_id'])
            );
            $this->options[$table] = array_map(
                static fn (int|string $code, string $label): array => [
                    'value' => (string) $code,
                    'label' => (string) __($label),
                ],
                array_keys($rows),
                $rows
            );
        }
        return $this->options[$table];
    }
}
