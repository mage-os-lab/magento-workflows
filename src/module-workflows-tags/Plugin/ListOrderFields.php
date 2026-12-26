<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Plugin;

use MageOS\Tags\Model\OrderFieldManagement;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\WorkflowsTags\Model\Rule\OrderFieldsProvider;

/**
 * Offers the custom fields that orders of this shop use as variables, by their names
 */
class ListOrderFields
{
    public function __construct(
        private readonly OrderFieldManagement $orderFields
    ) {
    }

    /**
     * @param array<string, mixed>|null $entity
     * @return array<string, mixed>|null
     */
    public function afterGetEntity(TriggerRegistry $subject, ?array $entity, string $entityType): ?array
    {
        if ($entity === null || $entityType !== HydrationProviderInterface::TYPE_ORDER) {
            return $entity;
        }
        foreach ($this->orderFields->getKnownNames() as $code => $name) {
            $entity['fields'][] = [
                'name' => OrderFieldsProvider::FIELD . '.' . $code,
                'label' => (string) __('Custom field: %1', $name),
                'sample' => null,
            ];
        }
        return $entity;
    }
}
