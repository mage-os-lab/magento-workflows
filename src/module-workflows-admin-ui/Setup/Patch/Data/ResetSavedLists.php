<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Shows the new columns of the workflow and run lists to everyone. The grid remembers
 * the columns of each user and would keep the old ones. Views that users saved stay.
 */
class ResetSavedLists implements DataPatchInterface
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
        $this->moduleDataSetup->getConnection()->delete($this->moduleDataSetup->getTable('ui_bookmark'), [
            'namespace IN (?)' => [
                'mageos_workflows_listing',
                'mageos_workflow_executions_listing',
                'mageos_workflow_approvals_listing',
            ],
            'identifier IN (?)' => ['current', 'default'],
        ]);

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
