<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Model;

use MageOS\RMA\Api\Data\RMAInterface;
use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class RMA extends AbstractModel implements RMAInterface
{
    public function getEntityId(): ?int
    {
        return $this->getData('entity_id');
    }

    public function getIncrementId(): ?string
    {
        return $this->getData('increment_id');
    }

    public function getOrderId(): int
    {
        return (int) $this->getData('order_id');
    }

    public function getStoreId(): int
    {
        return (int) $this->getData('store_id');
    }

    public function getStatusId(): int
    {
        return (int) $this->getData('status_id');
    }

    public function setStatusId(int $statusId): self
    {
        return $this->setData('status_id', $statusId);
    }
}
