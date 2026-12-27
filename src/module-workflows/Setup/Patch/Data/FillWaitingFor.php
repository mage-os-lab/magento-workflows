<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Setup\Patch\Data;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Runs that were waiting before the column existed. An approval keeps the run at its
 * own step, a delay has moved it on to the next one.
 */
class FillWaitingFor implements DataPatchInterface
{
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
        $select = $connection->select()
            ->joinLeft(
                ['step' => $this->moduleDataSetup->getTable('mageos_workflow_execution_step')],
                'step.execution_id = run.execution_id AND step.step_key = run.current_step'
                . ' AND step.iteration IS NULL AND step.status = \'waiting\'',
                [
                    'waiting_for' => new Expression(
                        'CASE WHEN run.waiting_event IS NOT NULL THEN \'event\''
                        . ' WHEN step.error IS NOT NULL THEN \'retry\''
                        . ' WHEN step.step_execution_id IS NOT NULL THEN \'approval\' ELSE \'time\' END'
                    ),
                ]
            )
            ->where('run.status = ?', 'waiting')
            ->where('run.waiting_for IS NULL');
        $connection->query($connection->updateFromSelect(
            $select,
            ['run' => $this->moduleDataSetup->getTable('mageos_workflow_execution')]
        ));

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
