<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

/**
 * Encode each field as a list of positions. For a total above 500 the model
 * sees "field 0 > position 1" and can choose 0, 1 or 2. Only the shop knows
 * the values, field names, labels, condition classes and units.
 */
class ScenarioChoices
{
    /** @var array<string, string[]> */
    private array $options = [];

    /** @var array<string, string> */
    private array $labels = [];

    private int $remaining = 24;
    /** @var array<array-key, mixed> */
    private array $rule = [];

    /**
     * @param array<string, mixed> $catalog
     */
    private function __construct(private readonly array $catalog)
    {
    }

    /**
     * Reject a whole tree when any comparison is unsupported. Dropping one
     * condition would change which outcome the merchant is testing.
     *
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $catalog
     */
    public static function prepare(array $tree, array $catalog): ?self
    {
        $choices = new self($catalog);
        $rule = $choices->collect($tree);
        if ($rule === null) {
            return null;
        }
        $choices->rule = $choices->positions($rule);
        return $choices;
    }

    /**
     * @return array{choices: int[], rule: array<array-key, mixed>} safe to send to the provider
     */
    public function question(): array
    {
        return ['choices' => array_values(array_map('count', $this->options)), 'rule' => $this->rule];
    }

    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return $this->labels;
    }

    /**
     * The provider may select an index, never supply a key or value.
     *
     * @return array<string, string>|null
     */
    public function values(mixed $answer): ?array
    {
        if (!is_array($answer) || !array_is_list($answer) || count($answer) !== count($this->options)) {
            return null;
        }
        $values = [];
        foreach ($this->options as $name => $options) {
            $index = $answer[count($values)];
            if (!is_int($index) || !isset($options[$index])) {
                return null;
            }
            $values[$name] = $options[$index];
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<array-key, mixed>|null the local tree, before assigning positions
     */
    private function collect(array $node): ?array
    {
        if (--$this->remaining < 0) {
            return null;
        }
        if (!array_key_exists('conditions', $node)) {
            return $this->comparison($node);
        }
        $mode = $node['aggregator'] ?? null;
        $expected = $node['value'] ?? null;
        if (($node['type'] ?? null) !== $this->catalog['root']
            || !in_array($mode, ['any', 'all'], true)
            || !in_array($expected, ['0', '1', 0, 1, true, false], true)
            || !is_array($node['conditions']) || !$node['conditions']
        ) {
            return null;
        }
        $children = [];
        foreach ($node['conditions'] as $child) {
            $part = is_array($child) ? $this->collect($child) : null;
            if ($part === null) {
                return null;
            }
            $children[] = $part;
        }
        return [$mode => $children, 'expected' => (bool) $expected];
    }

    /**
     * Use the same attributes as the editor. Never vary the record, customer,
     * store or website that a test can read, or a link to another record.
     *
     * @param array<string, mixed> $node
     * @return array<int, string>|null
     */
    private function comparison(array $node): ?array
    {
        $name = $node['attribute'] ?? null;
        $field = is_string($name) ? ($this->catalog['fields'][$name] ?? null) : null;
        $operator = $node['operator'] ?? null;
        $value = $node['value'] ?? null;
        if (!$field || ($node['type'] ?? null) !== $field['type']
            || !preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $name)
            || preg_match('/(?:^|_)ids?$/', $name)
            || !in_array($operator, ['==', '!=', '>', '>=', '<', '<='], true)
            || !is_scalar($value) || strlen((string) $value) > 100 || str_contains((string) $value, '{{')
        ) {
            return null;
        }
        $value = (string) $value;
        if ($field['input'] === 'numeric') {
            if (!preg_match('/\A-?[0-9]{1,10}(?:\.[0-9]{1,4})?\z/', $value)) {
                return null;
            }
            $value = self::number((float) $value);
            $unit = in_array($name, ['total_qty_ordered', 'items_count', 'items_qty', 'qty'], true) ? 1 : 0.01;
            $values = $this->options[$name] ?? [];
            foreach ([-$unit, 0, $unit] as $offset) {
                $candidate = (float) $value + $offset;
                if ($candidate >= 0 || !in_array($name, [
                    'grand_total', 'base_grand_total', 'subtotal', 'total_qty_ordered', 'items_qty', 'items_count',
                ], true)) {
                    $values[] = self::number($candidate);
                }
            }
            if (!in_array($value, $values, true)) {
                return null;
            }
            sort($values, SORT_NUMERIC);
            $this->options[$name] = array_values(array_unique($values));
        } elseif (in_array($field['input'], ['select', 'boolean'], true)
            && in_array($operator, ['==', '!='], true)
        ) {
            $options = $field['input'] === 'boolean' ? ['0', '1'] : array_map('strval', array_keys($field['options']));
            if (!in_array($value, $options, true) || count($options) < 2) {
                return null;
            }
            $this->options[$name] = $options;
        } else {
            return null;
        }
        $this->labels[$name] = $field['label'];
        return [$name, $operator, $value];
    }

    /**
     * All comparisons of one field must use the same positions, even for ranges.
     *
     * @param array<array-key, mixed> $rule
     * @return array<array-key, mixed>
     */
    private function positions(array $rule): array
    {
        if (array_is_list($rule)) {
            [$name, $operator, $value] = $rule;
            return [
                array_search($name, array_keys($this->options), true),
                $operator,
                array_search($value, $this->options[$name], true),
            ];
        }
        $mode = array_key_first($rule);
        $rule[$mode] = array_map($this->positions(...), $rule[$mode]);
        return $rule;
    }

    private static function number(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.');
    }
}
