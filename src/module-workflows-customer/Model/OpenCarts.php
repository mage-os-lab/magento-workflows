<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory;

/**
 * Carts a customer hasn't ordered yet. Magento keeps them when the account is
 * gone, and "Cart Abandoned" would still email the customer about them.
 */
class OpenCarts
{
    /**
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * Delete the customer's open carts with the name and address in them
     *
     * @param int $customerId
     * @return void
     */
    public function delete(int $customerId): void
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('customer_id', ['eq' => $customerId]);
        $collection->addFieldToFilter('is_active', ['eq' => 1]);
        /** @var Quote $cart */
        foreach ($collection->getItems() as $cart) {
            $cart->delete();
        }
    }
}
