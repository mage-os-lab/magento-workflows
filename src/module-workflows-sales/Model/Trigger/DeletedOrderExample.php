<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Model\Trigger;

use MageOS\Workflows\Model\Trigger\TriggerFormInterface;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/** A deleted order cannot be picked from the shop or used to start a manual run. */
class DeletedOrderExample implements TriggerFormInterface
{
    public function __construct(
        private readonly TriggerRegistry $triggers
    ) {
    }

    public function getForm(): array
    {
        $fields = $this->triggers->getEntity('deleted_order')['fields'] ?? [];
        $sample = array_column($fields, 'sample', 'name');
        return [
            'fields' => [],
            'exampleOnly' => (string) __('This preview uses example order ID %1. No order is deleted.', $sample['entity_id']),
        ];
    }
}
