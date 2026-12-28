<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * The relations of the form field "Related Records". It offers all of them, because the form doesn't
 * know the chosen trigger; FanOutAlignmentCheck refuses what doesn't fit when saving.
 */
class FanOutRelation implements OptionSourceInterface
{
    public function __construct(
        private readonly RelationPool $relationPool,
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        $options = [['value' => '', 'label' => (string) __('None, run once for the record it starts with')]];
        foreach ($this->relationPool->getAll() as $relation) {
            $options[] = [
                'value' => $relation->getCode(),
                'label' => sprintf(
                    '%s → %s (%s)',
                    $this->getTypeLabel($relation->getSourceEntityType()),
                    $this->getTypeLabel($relation->getTargetEntityType()),
                    __($relation->getLabel())
                ),
            ];
        }
        return $options;
    }

    private function getTypeLabel(string $entityType): string
    {
        return (string) __((string) ($this->triggerRegistry->getEntity($entityType)['label'] ?? $entityType));
    }
}
