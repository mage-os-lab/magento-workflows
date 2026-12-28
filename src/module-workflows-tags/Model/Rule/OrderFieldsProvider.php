<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model\Rule;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * The custom fields of an order: {{ trigger.fields.invoice_number }}
 */
class OrderFieldsProvider implements AggregateProviderInterface
{
    public const FIELD = 'fields';

    public function __construct(
        private readonly OrderFieldManagementInterface $orderFields
    ) {
    }

    /**
     * Not a condition of its own: "Any other value" compares them
     *
     * @inheritDoc
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAttributeMetadata(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAggregates(int $entityId): array
    {
        $fields = [];
        try {
            foreach ($this->orderFields->getList($entityId) as $field) {
                $fields[$field->getCode()] = $field->getValue();
            }
        } catch (NoSuchEntityException $e) {
            return [];
        }
        return [self::FIELD => $fields];
    }
}
