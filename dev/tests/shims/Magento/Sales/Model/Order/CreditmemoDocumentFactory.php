<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Model\Order;

/**
 * Standalone-runner shim, see README.md.
 */
class CreditmemoDocumentFactory
{
    /**
     * @param mixed $order
     * @param array $items
     * @return mixed
     */
    public function createFromOrder($order, array $items = [])
    {
        throw new \RuntimeException('createFromOrder() not implemented in shim');
    }
}
