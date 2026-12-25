<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * Several runs can work on one order at the same moment, for example with more than one consumer. Without a turn for
 * each of them, all of them would see an order that isn't invoiced, shipped or refunded yet.
 */
class OrderLock
{
    private const NAME = 'mageos_workflow_order_';
    private const WAIT_SECONDS = 30;

    /**
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * Do something with the order as it is now, while no other run does
     *
     * @param Order $order from the repository
     * @param callable $work returns the result of the step
     * @return ActionResultInterface
     */
    public function with(Order $order, callable $work): ActionResultInterface
    {
        $orderId = (int)$order->getEntityId();
        if (!$this->lockManager->lock(self::NAME . $orderId, self::WAIT_SECONDS)) {
            return ActionResult::failure(
                (string)__('Another run is working on order %1 right now.', $order->getIncrementId()),
                true
            );
        }
        try {
            // Magento's repository keeps returning this object, so it is the one to read again
            $order->reset()->load($orderId);
            return $work();
        } finally {
            $this->lockManager->unlock(self::NAME . $orderId);
        }
    }
}
