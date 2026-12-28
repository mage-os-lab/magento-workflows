<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Rule\Model\Condition\AbstractCondition;

/**
 * Guards the condition class names stored in serialized trees.
 *
 * Magento's rule combine catches the "class does not exist" error while it
 * loads a tree, logs it and carries on without the condition. A combine
 * without children validates to true, so one stale class name silently turns
 * "only orders over 1,000" into "every order". This class makes that
 * impossible: renamed classes are mapped to their current name, and anything
 * that still can't be loaded is reported so callers can refuse it.
 */
class ConditionTypeResolver
{
    /**
     * @param array<string, string> $renamedTypes former class name => current class name (di.xml)
     */
    public function __construct(
        private readonly array $renamedTypes = []
    ) {
    }

    /**
     * Map renamed condition classes in a decoded tree to their current names.
     *
     * @param array<string, mixed> $tree
     * @return array<string, mixed>
     */
    public function normalizeTree(array $tree): array
    {
        if (isset($tree['type']) && is_string($tree['type'])) {
            $type = ltrim($tree['type'], '\\');
            $tree['type'] = $this->renamedTypes[$type] ?? $tree['type'];
        }
        foreach ($tree as $key => $value) {
            if (is_array($value)) {
                $tree[$key] = $this->normalizeTree($value);
            }
        }
        return $tree;
    }

    /**
     * Same for the stored JSON. Returns the input unchanged when there is
     * nothing to rename, so untouched documents stay byte-identical.
     */
    public function normalizeSerialized(?string $serialized): ?string
    {
        if ($serialized === null || trim($serialized) === '') {
            return $serialized;
        }
        $tree = json_decode($serialized, true);
        if (!is_array($tree)) {
            return $serialized;
        }
        $normalized = $this->normalizeTree($tree);
        return $normalized === $tree
            ? $serialized
            : (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Same for every tree embedded in a definition (branch steps, switch cases).
     */
    public function normalizeDefinition(string $definitionJson): string
    {
        return $this->mapDefinition(
            $definitionJson,
            fn (string $serialized): string => (string) $this->normalizeSerialized($serialized)
        );
    }

    /**
     * Changes the stored trees of a definition and leaves everything else as it is.
     *
     * @param \Closure(string): string $map
     */
    public function mapDefinition(string $definitionJson, \Closure $map): string
    {
        $definition = json_decode($definitionJson, true);
        if (!is_array($definition) || !is_array($definition['steps'] ?? null)) {
            return $definitionJson;
        }
        $changed = false;
        foreach ($definition['steps'] as $stepKey => $step) {
            if (!is_array($step)) {
                continue;
            }
            $changed = $this->mapNode($step, $map) || $changed;
            foreach (is_array($step['cases'] ?? null) ? $step['cases'] : [] as $index => $case) {
                if (is_array($case)) {
                    $changed = $this->mapNode($case, $map) || $changed;
                    $step['cases'][$index] = $case;
                }
            }
            $definition['steps'][$stepKey] = $step;
        }
        if (!$changed) {
            return $definitionJson;
        }
        // Re-encode only what changed: decoding to arrays would turn every
        // empty object ("config": {}) into a list, so patch the original.
        $document = json_decode($definitionJson);
        foreach ($definition['steps'] as $stepKey => $step) {
            if (isset($step['conditions_serialized'])) {
                $document->steps->{$stepKey}->conditions_serialized = $step['conditions_serialized'];
            }
            foreach (is_array($step['cases'] ?? null) ? $step['cases'] : [] as $index => $case) {
                if (isset($case['conditions_serialized'])) {
                    $document->steps->{$stepKey}->cases[$index]->conditions_serialized
                        = $case['conditions_serialized'];
                }
            }
        }
        return (string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Condition types in a decoded tree that this installation can't load.
     *
     * @param array<string, mixed> $tree
     * @return string[]
     */
    public function findUnknownTypes(array $tree): array
    {
        $unknown = [];
        if (array_key_exists('type', $tree) || array_key_exists('conditions', $tree)) {
            $type = $tree['type'] ?? null;
            if (!is_string($type) || !is_subclass_of($type, AbstractCondition::class)) {
                $unknown[] = is_string($type) ? $type : '';
            }
        }
        foreach (is_array($tree['conditions'] ?? null) ? $tree['conditions'] : [] as $child) {
            array_push($unknown, ...$this->findUnknownTypes(is_array($child) ? $child : ['type' => null]));
        }
        return array_values(array_unique($unknown));
    }

    /**
     * @param array<string, mixed> $node
     * @param \Closure(string): string $map
     */
    private function mapNode(array &$node, \Closure $map): bool
    {
        $before = $node['conditions_serialized'] ?? null;
        if (!is_string($before)) {
            return false;
        }
        $node['conditions_serialized'] = $map($before);
        return $node['conditions_serialized'] !== $before;
    }
}
