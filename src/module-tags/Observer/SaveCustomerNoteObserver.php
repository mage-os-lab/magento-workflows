<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Tags\Model\CustomerNote;

/**
 * Stores the note from the customer form in the admin. Magento's own save
 * leaves system attributes out.
 */
class SaveCustomerNoteObserver implements ObserverInterface
{
    public function __construct(
        private readonly CustomerNote $customerNote
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $data = $observer->getData('request')->getParam('customer');
        $note = is_array($data) ? ($data[CustomerNote::ATTRIBUTE] ?? null) : null;
        if (is_string($note)) {
            $this->customerNote->save((int) $observer->getData('customer')->getId(), $note);
        }
    }
}
