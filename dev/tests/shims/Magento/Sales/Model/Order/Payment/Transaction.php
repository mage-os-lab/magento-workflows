<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Model\Order\Payment;

use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Transaction extends AbstractModel
{
    public function getId()
    {
        return $this->getData('transaction_id');
    }
}
