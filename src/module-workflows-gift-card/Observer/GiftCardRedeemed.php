<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use MageOS\WorkflowsGiftCard\Model\GiftCardEvents;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;

/**
 * Notices gift cards that paid for a new order. The cards are charged earlier,
 * but get their money back when the order then fails.
 */
class GiftCardRedeemed implements ObserverInterface
{
    public function __construct(
        private readonly GiftCardEvents $giftCardEvents,
        private readonly FirstSave $firstSave
    ) {
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        if (!$order instanceof AbstractModel || !$order->getData('giftcard_code')
            || !$this->firstSave->isFirst($order)
        ) {
            return;
        }
        foreach (explode(',', (string) $order->getData('giftcard_code')) as $code) {
            $this->giftCardEvents->redeemed(
                $code,
                (int) $order->getData('entity_id'),
                (string) $order->getData('increment_id'),
                (int) $order->getData('store_id')
            );
        }
    }
}
