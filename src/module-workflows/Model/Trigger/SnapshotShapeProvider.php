<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

/**
 * Which fields the events for a record type have (di.xml), for conditions that can't load the record.
 * Null when nobody said, then ProfileCheck doesn't complain about single fields.
 */
class SnapshotShapeProvider
{
    /**
     * @param array<string, string[]> $attributesByEntityType entity type =>
     *        snapshot attribute codes
     */
    public function __construct(
        private readonly array $attributesByEntityType = []
    ) {
    }

    /**
     * @return string[]|null attribute codes, or null when the shape is not declared
     */
    public function getAttributes(string $entityType): ?array
    {
        if ($entityType === '' || !isset($this->attributesByEntityType[$entityType])) {
            return null;
        }
        $attributes = $this->attributesByEntityType[$entityType];
        if (!is_array($attributes)) {
            return null;
        }
        return array_values(array_filter(
            $attributes,
            static fn ($attribute): bool => is_string($attribute) && $attribute !== ''
        ));
    }
}
