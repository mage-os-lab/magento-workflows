<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Variable\VariableCatalog;

/**
 * Does every value that a new workflow uses exist at that point?
 */
class VariableCheck
{
    /** What the variable catalog doesn't list */
    private const STEP_VALUES = [
        Definition::STEP_WAIT => ['resolution', 'event'],
        Definition::STEP_APPROVAL => ['resolution', 'note', 'decided_by', 'payload', 'task_uuid'],
    ];
    private const ITEM_FIELDS = [
        'sku', 'name', 'qty_ordered', 'qty', 'price', 'row_total', 'product_id', 'order_id', 'quote_id',
    ];

    public function __construct(
        private readonly VariableCatalog $variables,
        private readonly TextPaths $texts
    ) {
    }

    /**
     * @param array<string, mixed> $fields see WorkflowFields
     * @param array<string, mixed>|null $current what was used before may stay
     * @return string[]
     */
    public function findProblems(array $fields, ?array $current): array
    {
        try {
            $definition = Definition::fromJson((string) $fields['definition']);
        } catch (\InvalidArgumentException $e) {
            return []; // the validators report it
        }
        $known = [];
        foreach ($current === null ? [] : [$current['definition'], $current['conditions_serialized']] as $json) {
            $known += array_flip($this->getPaths(json_decode((string) $json, true)));
        }
        if ($current !== null && array_diff_assoc(
            array_intersect_key($fields, ['trigger_type' => 1, 'trigger_ref' => 1, 'entity_type' => 1]),
            $current
        )) {
            // Values of the old start are gone
            $known = array_filter(
                $known,
                static fn (int|string $path): bool => !str_starts_with((string) $path, 'trigger.'),
                ARRAY_FILTER_USE_KEY
            );
        }
        $trigger = $this->variables->getVariables(
            (string) $fields['trigger_type'],
            (string) $fields['trigger_ref'],
            (string) $fields['entity_type']
        );
        $payload = $this->variables->getSamplePayload(
            (string) $fields['trigger_type'],
            (string) $fields['trigger_ref'],
            (string) $fields['entity_type'],
            0
        );
        $problems = $this->findUnknown(
            json_decode((string) $fields['conditions_serialized'], true),
            array_column($trigger, null, 'path'),
            $known,
            'The conditions'
        );
        foreach ($definition->getSteps() as $key => $step) {
            $key = (string) $key;
            $available = array_column(
                [...$trigger, ...$this->variables->getStepVariables($definition, $key, $trigger, $payload)],
                null,
                'path'
            );
            foreach ($definition->getStepsBefore($key) as $before) {
                foreach (self::STEP_VALUES[$definition->getStep($before)['type'] ?? ''] ?? [] as $name) {
                    $available['steps.' . $before . '.' . $name] = [];
                }
            }
            $loop = $definition->getLoopOf($key);
            if ($loop !== null && !array_filter(array_keys($available), static fn (string $path): bool
                => str_starts_with($path, 'item.'))
            ) {
                $available += array_fill_keys(array_map(
                    static fn (string $name): string => 'item.' . $name,
                    self::ITEM_FIELDS
                ), []);
            }
            array_push($problems, ...$this->findUnknown($step, $available, $known, sprintf('Step "%s"', $key)));
            // These shop-wide customer attributes can differ from a website segment's actual totals.
            if (in_array($fields['trigger_ref'], ['customer.segment_joined', 'customer.segment_left'], true)
                && ($step['type'] ?? '') === Definition::STEP_ACTION
            ) {
                $added = array_diff($this->getPaths($step['config'] ?? []), array_keys($known));
                $totals = array_intersect(['trigger.lifetime_sales', 'trigger.avg_order_value', 'trigger.orders_count'], $added);
                if ($totals) {
                    $problems[] = sprintf(
                        'Step "%s": omit %s. These values can span several websites and do not account for refunds. '
                        . 'Describe the change in membership without including totals.',
                        $key,
                        implode(', ', $totals)
                    );
                }
            }
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $available by path
     * @param array<string, mixed> $known by path
     * @return string[]
     */
    private function findUnknown(mixed $data, array $available, array $known, string $where): array
    {
        $problems = [];
        foreach ($this->getPaths($data) as $path) {
            if (str_starts_with($path, 'secrets.') && !isset($known[$path])) {
                $problems[] = sprintf('%s: keys and passwords can\'t be used here.', $where);
            } elseif (!isset($known[$path]) && !$this->isAvailable($path, $available)) {
                $problems[] = sprintf(
                    '%s uses "%s", which doesn\'t exist there. Use a value of the record type, of the event or of an '
                    . 'earlier step.',
                    $where,
                    $path
                );
            }
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $available
     */
    private function isAvailable(string $path, array $available): bool
    {
        if (isset($available[$path])) {
            return true;
        }
        // A part of a list or of another system's answer: trigger.items.size, steps.ask.response.id
        for ($end = strrpos($path, '.'); $end !== false; $end = strrpos($path, '.')) {
            $path = substr($path, 0, $end);
            if (substr_count($path, '.') >= 1 && isset($available[$path])
                && (str_starts_with($path, 'steps.') || ($available[$path]['type'] ?? '') === 'list'
                    || $path === 'trigger.items')
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function getPaths(mixed $data): array
    {
        $paths = [];
        foreach (is_array($data) ? $data : [] as $name => $value) {
            if (is_array($value)) {
                array_push($paths, ...$this->getPaths($value));
                continue;
            }
            if (!is_string($value) || $value === '') {
                continue;
            }
            $nested = $value[0] === '{' ? json_decode($value, true) : null;
            if (is_array($nested)) {
                array_push($paths, ...$this->getPaths($nested));
            } elseif (in_array($name, ['list', 'attribute'], true)) {
                if (preg_match('/^(trigger|steps|item|loop|workflow|secrets)\.[\w.\-]+$/', $value)) {
                    $paths[] = $value;
                }
            } else {
                array_push($paths, ...$this->texts->find($value));
            }
        }
        return array_values(array_unique($paths));
    }
}
