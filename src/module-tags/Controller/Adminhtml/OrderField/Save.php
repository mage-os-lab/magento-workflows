<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\OrderField;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Controller\Adminhtml\AbstractJsonAction;
use MageOS\Tags\Model\RecordPermission;
use Psr\Log\LoggerInterface;

/**
 * Sets a custom field of an order. POST order_id, name, value => {"code", "name", "value"}
 */
class Save extends AbstractJsonAction implements HttpPostActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RecordPermission $permission,
        private readonly OrderFieldManagementInterface $orderFields
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return $this->permission->canChangeOrderFields();
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $field = $this->orderFields->set(
            (int) $this->getText('order_id'),
            $this->getText('name'),
            $this->getText('value')
        );
        return ['code' => $field->getCode(), 'name' => $field->getName(), 'value' => $field->getValue()];
    }
}
