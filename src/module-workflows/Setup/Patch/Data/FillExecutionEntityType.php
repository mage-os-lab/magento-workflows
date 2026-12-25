<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Older runs don't know what kind of record they ran for. Without it they are missing
 * on the order, customer and product page and in the search.
 */
class FillExecutionEntityType implements DataPatchInterface
{
    private const BATCH_SIZE = 50000;

    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('mageos_workflow_execution');
        // Retention can leave large holes in execution IDs. Skip empty ranges.
        $through = 0;
        do {
            $first = $connection->fetchOne(
                $connection->select()->from($table, 'execution_id')
                    ->where('execution_id > ?', $through)
                    ->where('entity_type IS NULL')
                    ->order('execution_id ASC')
                    ->limit(1)
            );
            if ($first === false || $first === null) {
                break;
            }
            $through = (int) $first + self::BATCH_SIZE - 1;
            $select = $connection->select()
                ->join(
                    ['workflow' => $this->moduleDataSetup->getTable('mageos_workflow')],
                    'workflow.workflow_id = execution.workflow_id',
                    ['entity_type']
                )
                ->where('execution.execution_id >= ?', (int) $first)
                ->where('execution.execution_id <= ?', $through)
                ->where('execution.entity_type IS NULL');
            $connection->query($connection->updateFromSelect($select, ['execution' => $table]));
        } while (true);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
