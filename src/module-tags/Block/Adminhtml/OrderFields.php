<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Block\Adminhtml;

use Magento\Backend\Block\Template;
use MageOS\Tags\Api\Data\OrderFieldInterface;
use MageOS\Tags\Model\OrderFieldManagement;
use MageOS\Tags\Model\RecordPermission;

/**
 * The custom fields on the page of an order
 */
class OrderFields extends Template
{
    /**
     * @var string
     */
    protected $_template = 'MageOS_Tags::order-fields.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Template\Context $context,
        private readonly RecordPermission $permission,
        private readonly OrderFieldManagement $orderFields,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<string, mixed> for js/order-fields.js
     */
    public function getEditorConfig(): array
    {
        return [
            'orderId' => $this->getOrderId(),
            'fields' => $this->getFields(),
            'canChange' => $this->permission->canChangeOrderFields(),
            'names' => array_values($this->orderFields->getKnownNames()),
            'maxNameLength' => OrderFieldManagement::MAX_NAME_LENGTH,
            'maxValueLength' => OrderFieldManagement::MAX_VALUE_LENGTH,
            'saveUrl' => $this->getUrl('mageos_tags/orderField/save'),
            'deleteUrl' => $this->getUrl('mageos_tags/orderField/delete'),
        ];
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml(): string
    {
        return $this->getOrderId() > 0 && ($this->permission->canChangeOrderFields() || $this->getFields() !== [])
            ? parent::_toHtml()
            : '';
    }

    /**
     * @return array<int, array{code: string, name: string, value: string}>
     */
    private function getFields(): array
    {
        return array_map(static fn (OrderFieldInterface $field): array => [
            'code' => $field->getCode(),
            'name' => $field->getName(),
            'value' => $field->getValue(),
        ], $this->orderFields->getList($this->getOrderId()));
    }

    private function getOrderId(): int
    {
        return (int) $this->getRequest()->getParam('order_id');
    }
}
