<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Setup\Patch\Data;

use Magento\Framework\FlagManager;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\WorkflowsSales\Model\AbandonedCartDetector;
use MageOS\WorkflowsSales\Model\AgedRecords;
use MageOS\WorkflowsSales\Model\UnpaidInvoiceDetector;

/**
 * Carts and invoices used to be published for the setting of the shop only. Go on where that ended: none
 * twice, and none of those left out that came up during the upgrade.
 */
class KeepPublishedAges implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $setup,
        private readonly TriggerSettings $triggerSettings,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->setup->getConnection();
        foreach ([
            AbandonedCartDetector::EVENT_NAME => AbandonedCartDetector::FLAG_TABLE,
            UnpaidInvoiceDetector::EVENT_NAME => UnpaidInvoiceDetector::FLAG_TABLE,
        ] as $event => $table) {
            $table = $this->setup->getTable($table);
            $last = $connection->fetchOne($connection->select()->from($table, 'MAX(flagged_at)'));
            $age = $this->triggerSettings->getDefault($event);
            if ($last && $age > 0) {
                $connection->update($table, ['age' => $age], ['age = ?' => 0]);
                $this->flagManager->saveFlag(AgedRecords::getFlagCode($event), [$age => strtotime($last . ' UTC')]);
            }
        }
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
