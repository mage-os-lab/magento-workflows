<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Shipping\Model\Shipping;

use Magento\Framework\App\RequestInterface;
use Magento\Sales\Model\Order\Shipment;

/**
 * Standalone-runner shim, see README.md.
 */
class LabelGenerator
{
    public function create(Shipment $shipment, RequestInterface $request)
    {
        throw new \RuntimeException('create() not implemented in shim');
    }
}
