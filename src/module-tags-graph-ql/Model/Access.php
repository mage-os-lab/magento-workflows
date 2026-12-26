<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\TagsGraphQl\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Tags\Model\RecordPermission;

/**
 * Apply the REST record and operation permissions to the same API principal.
 */
class Access
{
    public function __construct(
        private readonly UserContextInterface $actor,
        private readonly AuthorizationInterface $authorization,
        private readonly RecordPermission $records
    ) {
    }

    /**
     * Only authenticated administrators and integrations may consult team data.
     */
    public function isAllowed(string $field, string $recordType = ''): bool
    {
        if (!in_array($this->actor->getUserType(), [
            UserContextInterface::USER_TYPE_ADMIN,
            UserContextInterface::USER_TYPE_INTEGRATION,
        ], true) || (int) $this->actor->getUserId() <= 0) {
            return false;
        }

        return match ($field) {
            'adminRecordTags' => $this->records->canView($recordType)
                && $this->authorization->isAllowed('MageOS_Tags::tags'),
            'updateAdminRecordTags' => $this->records->canChange($recordType),
            'adminOrderFields' => $this->records->canView('order')
                && $this->authorization->isAllowed('MageOS_Tags::tags'),
            'setAdminOrderField', 'removeAdminOrderField' => $this->records->canChangeOrderFields(),
            'adminCustomerNote', 'saveAdminCustomerNote' => $this->records->canView('customer')
                && $this->authorization->isAllowed('MageOS_Tags::customer_note'),
            default => false,
        };
    }
}
