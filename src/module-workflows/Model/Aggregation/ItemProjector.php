<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

use MageOS\Workflows\Model\Trigger\TriggerPayload;

/**
 * Keeps only the values of a record that a digest needs, so that its rows stay small
 * and hold little personal data: what identifies the record and what the conditions
 * use. A workflow that needs more in its texts lists them under "projection".
 */
class ItemProjector
{
    /**
     * Fields always retained so a batch item is identifiable regardless of the
     * projection.
     */
    private const IDENTITY_FIELDS = ['entity_id', 'increment_id', 'store_id', TriggerPayload::KEY_DELETED];

    /**
     * Resolve the field set for a workflow once (call per flush/dispatch, not
     * per item).
     *
     * @param string[] $explicitProjection AggregationConfig::getProjection()
     * @return string[] ordered, de-duplicated field allowlist
     */
    public function fieldsFor(array $explicitProjection, ?string $conditionsSerialized): array
    {
        $fields = self::IDENTITY_FIELDS;
        if ($explicitProjection !== []) {
            $fields = array_merge($fields, $explicitProjection);
        } else {
            $fields = array_merge($fields, $this->conditionAttributes($conditionsSerialized));
        }
        return array_values(array_unique($fields));
    }

    /**
     * @param array<string, mixed> $flatItem
     * @param string[] $fields resolved via fieldsFor()
     * @return array<string, mixed>
     */
    public function project(array $flatItem, array $fields): array
    {
        $projected = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $flatItem)) {
                $projected[$field] = $flatItem[$field];
            }
        }
        return $projected;
    }

    /**
     * Every `attribute` value referenced anywhere in the serialized condition
     * tree.
     *
     * @return string[]
     */
    private function conditionAttributes(?string $conditionsSerialized): array
    {
        if ($conditionsSerialized === null || trim($conditionsSerialized) === '') {
            return [];
        }
        $tree = json_decode($conditionsSerialized, true);
        if (!is_array($tree)) {
            return [];
        }
        $attributes = [];
        $this->collect($tree, $attributes);
        return array_values(array_unique($attributes));
    }

    /**
     * @param array<string, mixed> $node
     * @param string[] $attributes
     */
    private function collect(array $node, array &$attributes): void
    {
        $attribute = $node['attribute'] ?? null;
        if (is_string($attribute) && $attribute !== '') {
            $attributes[] = $attribute;
        }
        $children = $node['conditions'] ?? null;
        if (!is_array($children)) {
            return;
        }
        foreach ($children as $child) {
            if (is_array($child)) {
                $this->collect($child, $attributes);
            }
        }
    }
}
