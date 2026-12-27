<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\ObjectManagerInterface;
use Magento\SalesRule\Model\ResourceModel\Coupon\Collection;
use MageOS\Workflows\Model\Rule\Hydrator\CollectionRecordSource;

/**
 * Coupons with the name of the cart price rule they belong to.
 */
class CouponSource extends CollectionRecordSource
{
    public function __construct(
        DataObjectFactory $dataObjectFactory,
        ObjectManagerInterface $objectManager,
        private readonly ResourceConnection $resourceConnection
    ) {
        parent::__construct(
            $dataObjectFactory,
            $objectManager,
            'salesrule_coupon',
            Collection::class,
            'coupon_id',
            'code'
        );
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $coupon = parent::hydrate($entityId);
        if ($coupon !== null) {
            $connection = $this->resourceConnection->getConnection();
            $coupon->setData('rule_name', (string) $connection->fetchOne(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('salesrule'), ['name'])
                    ->where('rule_id = ?', (int) $coupon->getData('rule_id'))
            ));
        }
        return $coupon;
    }
}
