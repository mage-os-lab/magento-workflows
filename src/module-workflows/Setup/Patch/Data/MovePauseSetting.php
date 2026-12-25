<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Setup\Patch\Data;

use Magento\Framework\FlagManager;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;

/**
 * A shop that was paused in the configuration stays paused, but is started again on
 * the page of the workflows.
 */
class MovePauseSetting implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');
        $isPaused = $connection->fetchOne(
            $connection->select()
                ->from($table, 'value')
                ->where('path = ?', WorkflowSuppression::CONFIG_SUPPRESS_ALL)
                ->where('scope = ?', 'default')
        );
        if ($isPaused) {
            $this->flagManager->saveFlag(PauseSwitch::FLAG, [
                'paused' => true,
                'by' => Author::SYSTEM,
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        }
        $connection->delete($table, ['path = ?' => WorkflowSuppression::CONFIG_SUPPRESS_ALL]);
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
