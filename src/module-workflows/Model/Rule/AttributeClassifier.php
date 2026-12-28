<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use MageOS\Workflows\Model\Rule\Condition\CompareValue;

/**
 * Says what conditions need: only values that come with the event, or the record from
 * the database. The form shows that, and a digest may only use values of the event.
 *
 * Some conditions always need the database, whatever they compare. They are listed in
 * di.xml under `hydrationForcingNodeTypes`.
 */
class AttributeClassifier
{
    /**
     * @param string[] $hydrationForcingNodeTypes condition-node "type" values
     *        that force hydration regardless of attributes (di.xml-registered)
     */
    public function __construct(
        private readonly array $hydrationForcingNodeTypes = []
    ) {
    }

    /**
     * @param array<string, mixed> $conditionTree decoded salesrule-style condition tree
     *        (nodes: type/attribute/operator/value, children under "conditions")
     * @param string[] $snapshotAttributes attribute codes present in the
     *        trigger payload snapshot
     * @return array{in_snapshot: string[], needs_hydration: string[], forcing_node_types: string[]}
     */
    public function classify(array $conditionTree, array $snapshotAttributes): array
    {
        $attributes = [];
        $forcingTypes = [];
        $this->collect($conditionTree, $attributes, $forcingTypes);

        $result = [
            'in_snapshot' => [],
            'needs_hydration' => [],
            'forcing_node_types' => array_values(array_unique($forcingTypes)),
        ];
        foreach (array_values(array_unique($attributes)) as $attribute) {
            $bucket = in_array($attribute, $snapshotAttributes, true) ? 'in_snapshot' : 'needs_hydration';
            $result[$bucket][] = $attribute;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $node
     * @param string[] $attributes
     * @param string[] $forcingTypes
     */
    private function collect(array $node, array &$attributes, array &$forcingTypes): void
    {
        $attribute = $node['attribute'] ?? null;
        // A compared value is already part of the run, whatever it is
        $isValue = ($node['type'] ?? null) === CompareValue::class;
        if (!$isValue && is_string($attribute) && $attribute !== '') {
            $attributes[] = $attribute;
        }
        $type = $node['type'] ?? null;
        if (is_string($type) && in_array($type, $this->hydrationForcingNodeTypes, true)) {
            $forcingTypes[] = $type;
        }
        $children = $node['conditions'] ?? null;
        if (!is_array($children)) {
            return;
        }
        foreach ($children as $child) {
            if (is_array($child)) {
                $this->collect($child, $attributes, $forcingTypes);
            }
        }
    }
}
