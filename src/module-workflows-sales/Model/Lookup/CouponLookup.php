<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Coupons by code
 */
class CouponLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('salesrule_coupon')],
            ['coupon_id', 'code']
        );
    }

    protected function getIdField(): string
    {
        return 'coupon_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.code LIKE ?', $this->startsWith($query));
    }

    protected function getLabel(array $row): string
    {
        return (string) $row['code'];
    }
}
