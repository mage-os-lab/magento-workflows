<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use MageOS\WorkflowsSales\Controller\Index\Index;

/**
 * A customer opens the link to the cart on the phone, gets the products, and then signs in. Magento adds up
 * the cart of the visitor and the one of the account, so everything would be in there twice.
 */
class MergeCartOnceObserver implements ObserverInterface
{
    public function __construct(
        private readonly CheckoutSession $checkoutSession
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $cart = $observer->getEvent()->getData('quote');
        $visitorCart = $observer->getEvent()->getData('source');
        if (!$cart instanceof Quote || !$visitorCart instanceof Quote
            || (int) $cart->getId() !== (int) $this->checkoutSession->getData(Index::SESSION_SOURCE)
        ) {
            return;
        }
        foreach ($visitorCart->getAllVisibleItems() as $item) {
            foreach ($cart->getAllVisibleItems() as $sameItem) {
                if (!$sameItem->compare($item)) {
                    continue;
                }
                $more = $item->getQty() - $sameItem->getQty();
                $more > 0 ? $item->setQty($more) : $visitorCart->deleteItem($item);
                break;
            }
        }
        $this->checkoutSession->unsetData(Index::SESSION_SOURCE);
    }
}
