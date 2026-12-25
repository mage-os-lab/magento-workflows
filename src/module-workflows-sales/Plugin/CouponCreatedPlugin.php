<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Plugin;

use Magento\SalesRule\Model\Coupon;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes marketing.coupon.created. Coupons have no save event of their own.
 */
class CouponCreatedPlugin
{
    public const EVENT_NAME = 'marketing.coupon.created';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * Runs in the transaction of the save
     */
    public function afterAfterSave(Coupon $subject, Coupon $result): Coupon
    {
        if ($subject->isObjectNew()) {
            $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
                'entity_id' => (int) $subject->getId(),
            ]);
        }
        return $result;
    }
}
