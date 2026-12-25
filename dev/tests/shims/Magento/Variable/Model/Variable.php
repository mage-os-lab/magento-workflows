<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Variable\Model;

/**
 * Standalone-runner shim.
 */
class Variable extends \Magento\Framework\DataObject
{
    public function getId()
    {
        return $this->getData('variable_id');
    }

    public function setStoreId($storeId)
    {
        return $this->setData('store_id', $storeId);
    }

    public function getStoreId()
    {
        return $this->getData('store_id');
    }
}
