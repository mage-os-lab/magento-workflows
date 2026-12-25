<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\AuthorizationInterface;

/**
 * Tags belong to a record: whoever can't open orders can't see or change their tags either
 */
class RecordPermission
{
    public function __construct(
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @param string $type order, customer or product
     */
    public function canView(string $type): bool
    {
        $recordType = RecordType::tryFrom($type);

        return $recordType !== null && $this->authorization->isAllowed($recordType->getViewResource());
    }

    /**
     * @param string $type order, customer or product
     */
    public function canChange(string $type): bool
    {
        return $this->canView($type)
            && $this->authorization->isAllowed(RecordType::from($type)->getChangeResource());
    }

    public function canChangeOrderFields(): bool
    {
        return $this->canView(RecordType::Order->value)
            && $this->authorization->isAllowed('MageOS_Tags::order_fields');
    }
}
