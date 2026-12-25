<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Sales\Model\Order;

/**
 * Lets an order on hold keep the status "Suspected Fraud". Otherwise the order
 * page doesn't offer it, and the next comment sets the order back to "On Hold".
 */
class AllowFraudStatusOnHold implements DataPatchInterface
{
    /**
     * @param ModuleDataSetupInterface $setup
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $setup
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $connection = $this->setup->getConnection();
        $exists = $connection->fetchOne(
            $connection->select()
                ->from($this->setup->getTable('sales_order_status'), 'status')
                ->where('status = ?', Order::STATUS_FRAUD)
        );
        if ($exists) {
            // The storefront considers a status visible if any of its assignments is visible.
            $table = $this->setup->getTable('sales_order_status_state');
            $visible = $connection->fetchOne(
                $connection->select()->from($table, 'MAX(visible_on_front)')
                    ->where('status = ?', Order::STATUS_FRAUD)
            );
            // Leave an existing assignment exactly as the merchant configured it.
            $connection->insertOnDuplicate($table, [
                'status' => Order::STATUS_FRAUD,
                'state' => Order::STATE_HOLDED,
                'is_default' => 0,
                'visible_on_front' => (int) $visible,
            ], ['status']);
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
