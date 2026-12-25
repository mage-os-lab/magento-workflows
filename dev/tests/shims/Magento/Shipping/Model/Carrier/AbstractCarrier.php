<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Shipping\Model\Carrier;

use Magento\Framework\DataObject;

/**
 * Standalone-runner shim, see README.md.
 */
abstract class AbstractCarrier
{
    public function isShippingLabelsAvailable()
    {
        return false;
    }

    public function getContainerTypes(?DataObject $params = null)
    {
        return [];
    }

    public function getDeliveryConfirmationTypes(?DataObject $params = null)
    {
        return [];
    }

    public function getContentTypes(DataObject $params)
    {
        return [];
    }
}
