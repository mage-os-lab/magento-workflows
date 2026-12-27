<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;

/**
 * What is different between two versions, for the version history.
 */
class VersionSummary
{
    private const ADDED = 'added';
    private const REMOVED = 'removed';
    private const CHANGED = 'changed';

    /** Steps and settings a summary names before it only counts */
    private const MAX_PARTS = 4;

    public function __construct(
        private readonly StepNames $stepNames,
        private readonly ChangedValues $values
    ) {
    }

    /**
     * @param array<string, mixed> $before see WorkflowFields
     * @param array<string, mixed> $after
     * @return array<int, array{part: string, step: string, step_key: string|null, fields: string[], kind: string,
     *     values: array<int, array{field: string, from: string, to: string}>}>
     *     part: "settings" of the workflow, "start" or "step"
     */
    public function getChanges(array $before, array $after): array
    {
        $changes = [];
        $settings = array_filter([
            $before['name'] !== $after['name'] ? __('Name') : null,
            $before['website_ids'] !== $after['website_ids'] ? __('Websites') : null,
            $this->isDifferent($before, $after, ['fan_out_relation', 'fan_out_cap', 'loop_guard_depth'])
                ? __('Advanced settings')
                : null,
        ]);
        if ($settings !== []) {
            $changes[] = $this->change(
                'settings',
                __('Workflow'),
                null,
                $settings,
                self::CHANGED,
                $this->values->ofSettings($before, $after)
            );
        }
        $oldDefinition = (array) json_decode($before['definition'], true);
        $newDefinition = (array) json_decode($after['definition'], true);
        $entityType = (string) $after['entity_type'];
        $steps = $this->compareSteps($oldDefinition, $newDefinition, $entityType);
        $start = array_filter([
            $this->isDifferent($before, $after, ['trigger_type', 'trigger_ref', 'entity_type'])
                || $this->normalize($oldDefinition['trigger_config'] ?? null)
                    !== $this->normalize($newDefinition['trigger_config'] ?? null)
                ? __('What starts it')
                : null,
            $this->decode($before['conditions_serialized']) !== $this->decode($after['conditions_serialized'])
                ? __('Conditions')
                : null,
            $steps === [] && ($oldDefinition['entry'] ?? null) !== ($newDefinition['entry'] ?? null)
                ? __('What comes next')
                : null,
        ]);
        if ($start !== []) {
            $changes[] = $this->change('start', __('Start'), null, $start, self::CHANGED, [
                ...$this->values->ofStart($before, $after),
                ...$this->values->ofConditions(
                    (string) __('Conditions'),
                    $before['conditions_serialized'],
                    $after['conditions_serialized'],
                    $entityType
                ),
            ]);
        }
        return [...$changes, ...$steps];
    }

    /**
     * The same in one line
     *
     * @param array<string, mixed> $before see WorkflowFields
     * @param array<string, mixed> $after
     */
    public function describe(array $before, array $after): string
    {
        $parts = $before['name'] !== $after['name'] ? [(string) __('Renamed to "%1"', $after['name'])] : [];
        foreach ($this->getChanges($before, $after) as $change) {
            // The new name is there already
            $fields = $change['part'] === 'settings'
                ? array_diff($change['fields'], [(string) __('Name')])
                : $change['fields'];
            if ($change['kind'] === self::ADDED) {
                $parts[] = (string) __('%1 added', $change['step']);
            } elseif ($change['kind'] === self::REMOVED) {
                $parts[] = (string) __('%1 removed', $change['step']);
            } elseif ($fields !== []) {
                $parts[] = $change['step'] . ': ' . implode(', ', $fields);
            }
        }
        if ($parts === []) {
            return (string) __('Only the layout or notes changed');
        }
        $more = count($parts) - self::MAX_PARTS;

        return implode('; ', array_slice($parts, 0, self::MAX_PARTS))
            . ($more > 0 ? ' ' . __('and %1 more', $more) : '');
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<int, array<string, mixed>> see getChanges()
     */
    private function compareSteps(array $before, array $after, string $entityType): array
    {
        $old = array_filter((array) ($before['steps'] ?? []), 'is_array');
        $new = array_filter((array) ($after['steps'] ?? []), 'is_array');
        $changes = [];
        foreach (array_diff_key($new, $old) as $key => $step) {
            $changes[] = $this->change('step', $this->getName($step, $after, $key), $key, [], self::ADDED);
        }
        foreach (array_diff_key($old, $new) as $key => $step) {
            $changes[] = $this->change('step', $this->getName($step, $before, $key), $key, [], self::REMOVED);
        }
        // Every new step also changes what comes after the one before it. That goes without saying
        $isRewired = $changes === [];
        foreach (array_intersect_key($new, $old) as $key => $step) {
            [$fields, $values] = $this->compareStep($old[$key], $step, $isRewired, $entityType);
            [$oldName, $newName] = [$this->getOwnName($before, $key), $this->getOwnName($after, $key)];
            if ($oldName !== $newName) {
                $fields[] = $label = (string) __('Own name for this step');
                array_push($values, ...$this->values->pair($label, $oldName, $newName));
            }
            if ($fields !== []) {
                $name = $this->getName($step, $after, $key);
                $changes[] = $this->change('step', $name, $key, $fields, self::CHANGED, $values);
            }
        }
        return $changes;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array{array<int, \Magento\Framework\Phrase|string>, array<int, array{field: string, from: string,
     *     to: string}>} labels and values
     */
    private function compareStep(array $old, array $new, bool $withNextSteps, string $entityType): array
    {
        $fields = $values = [];
        if (($old['action'] ?? null) !== ($new['action'] ?? null) || ($old['type'] ?? null) !== ($new['type'] ?? null)) {
            $label = (string) __('What it does');

            return [[$label], $this->values->pair(
                $label,
                $this->stepNames->getName($old),
                $this->stepNames->getName($new)
            )];
        }
        $oldConfig = (array) ($old['config'] ?? []);
        $newConfig = (array) ($new['config'] ?? []);
        foreach (array_keys($newConfig + $oldConfig) as $name) {
            if ($this->normalize($oldConfig[$name] ?? null) !== $this->normalize($newConfig[$name] ?? null)) {
                $fields[] = $this->stepNames->getFieldName($new, (string) $name);
                array_push($values, ...$this->values->ofSetting(
                    $new,
                    (string) $name,
                    $oldConfig[$name] ?? null,
                    $newConfig[$name] ?? null,
                    $entityType
                ));
            }
        }
        [$oldRest, $oldNext] = $this->split($old);
        [$newRest, $newNext] = $this->split($new);
        foreach (array_keys($newRest + $oldRest) as $name) {
            if ($this->normalize($oldRest[$name] ?? null) !== $this->normalize($newRest[$name] ?? null)) {
                $fields[] = match ($name) {
                    'conditions_serialized' => __('Conditions'),
                    'cases' => __('Paths'),
                    'revalidate_entity' => __('Check with current data'),
                    default => $this->stepNames->getFieldName($new, (string) $name),
                };
                array_push($values, ...match ($name) {
                    'conditions_serialized' => $this->values->ofConditions(
                        (string) __('Conditions'),
                        $old['conditions_serialized'] ?? null,
                        $new['conditions_serialized'] ?? null,
                        $entityType
                    ),
                    'cases' => $this->values->ofPaths($old, $new, $entityType),
                    default => [],
                });
            }
        }
        if ($withNextSteps && $oldNext !== $newNext) {
            $fields[] = __('What comes next');
        }
        return [$fields, $values];
    }

    /**
     * What a step is apart from its settings, and where it leads
     *
     * @param array<string, mixed> $step
     * @return array{0: array<string, mixed>, 1: array<int|string, mixed>}
     */
    private function split(array $step): array
    {
        $next = array_filter(array_intersect_key($step, array_flip([...Definition::EDGE_FIELDS, 'default'])));
        $rest = array_diff_key(
            $step,
            array_flip([...Definition::EDGE_FIELDS, 'default', 'type', 'action', 'config'])
        );
        if (isset($rest['conditions_serialized'])) {
            $rest['conditions_serialized'] = $this->decode($rest['conditions_serialized']);
        }
        foreach ((array) ($rest['cases'] ?? []) as $index => $case) {
            if (is_array($case)) {
                $next['case_' . ($case['key'] ?? $index)] = $case['next'] ?? null;
                $rest['cases'][$index] = [
                    'next' => null,
                    'conditions_serialized' => $this->decode($case['conditions_serialized'] ?? null),
                ] + $case;
            }
        }
        ksort($next);

        return [$rest, $next];
    }

    /**
     * @param array<int|string, mixed> $labels
     * @param array<int, array{field: string, from: string, to: string}> $values
     * @return array<string, mixed> see getChanges()
     */
    private function change(
        string $part,
        string|\Stringable $step,
        int|string|null $key,
        array $labels,
        string $kind,
        array $values = []
    ): array {
        return [
            'part' => $part,
            'step' => (string) $step,
            'step_key' => $key === null ? null : (string) $key,
            'fields' => array_values(array_unique(array_map('strval', $labels))),
            'kind' => $kind,
            'values' => array_values($values),
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $definition
     */
    private function getName(array $step, array $definition, int|string $key): string
    {
        return $this->stepNames->getName($step, $this->getOwnName($definition, $key));
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function getOwnName(array $definition, int|string $key): string
    {
        $name = $definition['ui']['nodes'][$key]['title'] ?? '';

        return is_string($name) ? trim($name) : '';
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param string[] $names
     */
    private function isDifferent(array $before, array $after, array $names): bool
    {
        $names = array_flip($names);

        return array_intersect_key($before, $names) !== array_intersect_key($after, $names);
    }

    private function decode(mixed $json): mixed
    {
        return $this->normalize(is_string($json) ? json_decode($json, true) : $json);
    }

    /**
     * An empty setting is the same as none, and "500" the same as 500
     */
    private function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value === null || $value === '' ? null : (is_bool($value) ? (string) (int) $value : (string) $value);
        }
        $values = array_map([$this, 'normalize'], $value);
        if (!array_is_list($values)) {
            $values = array_filter($values, static fn (mixed $entry): bool => $entry !== null);
            ksort($values);
        }
        return $values ?: null;
    }
}
