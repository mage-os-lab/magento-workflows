<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Rule\Condition\CompareValue;

/**
 * Turns conditions as the AI writes them into the stored tree, and back.
 *
 *     {"match": "all", "conditions": [
 *         {"field": "record.grand_total", "op": ">", "value": "500"},
 *         {"about": "customer", "match": "all", "conditions": [{"field": "record.group_id", "op": "==", "value": "VIP"}]}
 *     ]}
 *
 * @phpstan-import-type Field from ConditionCatalog
 */
class ConditionCompiler
{
    public const OPERATORS = [
        '==' => '==',
        '!=' => '!=',
        '>' => '>',
        '>=' => '>=',
        '<' => '<',
        '<=' => '<=',
        'contains' => '{}',
        'not contains' => '!{}',
        'one of' => '()',
        'not one of' => '!()',
        'empty' => 'empty',
        'not empty' => '!empty',
    ];
    /** A value of the run instead of a field of the record */
    private const VARIABLE = '/^(trigger|steps|item|loop|workflow)\.[\w.\-]+$/';
    private const RECORD = 'record.';
    private const MAX_DEPTH = 4;
    private const SHOWN_OPTIONS = 40;

    public function __construct(
        private readonly ConditionCatalog $catalog
    ) {
    }

    /**
     * @param string[] $problems what the AI has to correct
     * @return string|null the serialized tree, null without conditions
     */
    public function compile(mixed $conditions, string $entity, array &$problems): ?string
    {
        if ($conditions === null || $conditions === [] || ($conditions['conditions'] ?? null) === []) {
            return null;
        }
        $catalog = $this->catalog->get($entity);
        if ($catalog === null) {
            $problems[] = sprintf('There are no conditions for "%s".', $entity);
            return null;
        }
        // One condition doesn't need a group
        if (is_array($conditions) && isset($conditions['field'])) {
            $conditions = ['conditions' => [$conditions]];
        }
        $tree = $this->compileGroup($conditions, $catalog, $catalog['fields'], $catalog['root'], $problems);

        return $tree === null ? null : (string) json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Whether stored conditions are about this kind of record
     */
    public function fits(string $serialized, string $entity): bool
    {
        $tree = json_decode($serialized, true);

        return is_array($tree) && ($tree['type'] ?? '') === ($this->catalog->get($entity)['root'] ?? null);
    }

    /**
     * @return array<string, mixed>|null null when the tree has something that has no short name
     */
    public function read(?string $serialized, string $entity): ?array
    {
        $tree = json_decode((string) $serialized, true);
        $catalog = $this->catalog->get($entity);
        if (!is_array($tree) || $catalog === null) {
            return null;
        }
        if (!isset($tree['conditions'])) {
            $tree = ['type' => $catalog['root'], 'conditions' => [$tree]];
        }
        return $this->readGroup($tree, $catalog, $catalog['fields'], $catalog['root']);
    }

    /**
     * @param array{root: string, groups: array<string, array{type: string, fields: array<string, Field>}>} $catalog
     * @param array<string, Field> $fields
     * @param string[] $problems
     * @return array<string, mixed>|null
     */
    private function compileGroup(
        mixed $group,
        array $catalog,
        array $fields,
        string $type,
        array &$problems,
        int $depth = 1
    ): ?array {
        $match = is_array($group) ? ($group['match'] ?? 'all') : null;
        if (!in_array($match, ['all', 'any'], true) || !is_array($group['conditions'] ?? null)) {
            $problems[] = 'Conditions need the form {"match": "all" or "any", "conditions": [...]}.';
            return null;
        }
        if ($depth > self::MAX_DEPTH) {
            $problems[] = 'The conditions are nested too deeply.';
            return null;
        }
        $children = [];
        foreach ($group['conditions'] as $condition) {
            if (is_array($condition) && isset($condition['about'])) {
                $code = is_string($condition['about']) ? $condition['about'] : '?';
                $about = $catalog['groups'][$code] ?? null;
                if ($about === null) {
                    $problems[] = sprintf(
                        'Conditions can\'t be about "%s". Possible: %s.',
                        $code,
                        implode(', ', array_keys($catalog['groups'])) ?: 'nothing else'
                    );
                    continue;
                }
                $child = $this->compileGroup(
                    $condition,
                    ['groups' => []] + $catalog,
                    $about['fields'],
                    $about['type'],
                    $problems,
                    $depth + 1
                );
                if ($child !== null) {
                    $children[] = ['value' => ($condition['found'] ?? true) === false ? '0' : '1'] + $child;
                }
                continue;
            }
            $children[] = is_array($condition) && isset($condition['conditions'])
                ? $this->compileGroup($condition, $catalog, $fields, $type, $problems, $depth + 1)
                : $this->compileCondition($condition, $type, $catalog['root'], $fields, $problems);
        }
        return [
            'type' => $type,
            'aggregator' => $match,
            'value' => '1',
            'conditions' => array_values(array_filter($children)),
        ];
    }

    /**
     * @param array<string, Field> $fields
     * @param string[] $problems
     * @return array<string, mixed>|null
     */
    private function compileCondition(
        mixed $condition,
        string $type,
        string $root,
        array $fields,
        array &$problems
    ): ?array {
        $name = is_array($condition) ? ($condition['field'] ?? null) : null;
        if (!is_string($name)) {
            $problems[] = 'A condition needs the form {"field": "...", "op": "...", "value": "..."}.';
            return null;
        }
        $operator = self::OPERATORS[is_string($condition['op'] ?? null) ? $condition['op'] : ''] ?? null;
        $value = $condition['value'] ?? '';
        $values = array_map(
            static fn (mixed $one): string => match (true) {
                is_bool($one) => (string) (int) $one,
                is_scalar($one) => (string) $one,
                default => '',
            },
            is_array($value) ? array_values($value) : [$value]
        );
        if ($operator === null) {
            $problems[] = sprintf(
                'The condition on "%s" needs an "op" out of: %s.',
                $name,
                implode(', ', array_keys(self::OPERATORS))
            );
            return null;
        }
        if (in_array($operator, ['empty', '!empty'], true)) {
            $values = [''];
        }
        $isSearch = !class_exists($root);
        if (!$isSearch && preg_match(self::VARIABLE, $name)) {
            return $this->leaf(CompareValue::class, $name, $operator, $values);
        }
        $code = str_starts_with($name, self::RECORD) ? substr($name, strlen(self::RECORD)) : $name;
        $field = $fields[$code] ?? null;
        if ($field === null) {
            $hint = $isSearch && $fields !== []
                ? 'Search with record.<field> from: ' . implode(', ', array_slice(array_keys($fields), 0, 60)) . '.'
                : 'Use the fields listed for this record.';
            $problems[] = sprintf('There is no condition field "%s". %s', $name, $hint);
            return null;
        }
        // A select only knows "is", so a list of values becomes a group
        $isSplit = $type === $root && in_array($operator, ['()', '!()'], true)
            && !in_array($operator, $field['operators'], true) && in_array('==', $field['operators'], true);
        if (!$isSplit && $field['operators'] !== [] && !in_array($operator, $field['operators'], true)) {
            $problems[] = sprintf(
                'The condition on "%s" can only use: %s.',
                $name,
                implode(', ', array_keys(array_intersect(self::OPERATORS, $field['operators'])))
            );
            return null;
        }
        if ($field['options'] !== []) {
            $values = $this->findOptions($name, $field['options'], $operator, $values, $problems);
        }
        if ($values === null) {
            return null;
        }
        if (!$isSplit) {
            return $this->leaf($field['type'], $code, $operator, $values);
        }
        return [
            'type' => $type,
            'aggregator' => $operator === '()' ? 'any' : 'all',
            'value' => '1',
            'conditions' => array_map(
                fn (string $one): array => $this->leaf($field['type'], $code, $operator === '()' ? '==' : '!=', [$one]),
                count($values) === 1 ? array_map('trim', explode(',', $values[0])) : $values
            ),
        ];
    }

    /**
     * The AI may write the name of an option, the shop needs its value
     *
     * @param array<array-key, string> $options
     * @param string[] $values
     * @param string[] $problems
     * @return string[]|null
     */
    private function findOptions(
        string $name,
        array $options,
        string $operator,
        array $values,
        array &$problems
    ): ?array {
        if (in_array($operator, ['empty', '!empty'], true)) {
            return $values;
        }
        if (in_array($operator, ['()', '!()'], true) && count($values) === 1) {
            $values = array_map('trim', explode(',', $values[0]));
        }
        $found = [];
        foreach ($values as $value) {
            $match = str_contains($value, '{{') ? $value : null;
            foreach ($options as $code => $label) {
                if ((string) $code === $value || mb_strtolower(trim($label)) === mb_strtolower(trim($value))) {
                    $match = (string) $code;
                    break;
                }
            }
            if ($match === null) {
                $problems[] = sprintf(
                    '"%s" is no value of "%s". Possible: %s.',
                    $value,
                    $name,
                    implode(', ', array_slice($options, 0, self::SHOWN_OPTIONS))
                );
                return null;
            }
            $found[] = $match;
        }
        return $found;
    }

    /**
     * @param string[] $values
     * @return array<string, string>
     */
    private function leaf(string $type, string $attribute, string $operator, array $values): array
    {
        return [
            'type' => $type,
            'attribute' => $attribute,
            'operator' => $operator,
            'value' => implode(',', $values),
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param array{root: string, groups: array<string, array{type: string, fields: array<string, Field>}>} $catalog
     * @param array<string, Field> $fields
     * @return array<string, mixed>|null
     */
    private function readGroup(array $node, array $catalog, array $fields, string $type): ?array
    {
        if (($node['type'] ?? '') !== $type || !in_array((string) ($node['value'] ?? '1'), ['1', ''], true)) {
            return null;
        }
        $conditions = [];
        foreach ((array) ($node['conditions'] ?? []) as $child) {
            $read = is_array($child) ? $this->readNode($child, $catalog, $fields, $type) : null;
            if ($read === null) {
                return null;
            }
            $conditions[] = $read;
        }
        return ['match' => ($node['aggregator'] ?? 'all') === 'any' ? 'any' : 'all', 'conditions' => $conditions];
    }

    /**
     * @param array<string, mixed> $node
     * @param array{root: string, groups: array<string, array{type: string, fields: array<string, Field>}>} $catalog
     * @param array<string, Field> $fields
     * @return array<string, mixed>|null
     */
    private function readNode(array $node, array $catalog, array $fields, string $type): ?array
    {
        if (isset($node['conditions'])) {
            foreach ($catalog['groups'] as $code => $group) {
                if ($group['type'] === ($node['type'] ?? '')) {
                    $isFound = (string) ($node['value'] ?? '1') !== '0';
                    $read = $this->readGroup(
                        ['value' => '1'] + $node,
                        ['groups' => []] + $catalog,
                        $group['fields'],
                        $group['type']
                    );
                    return $read === null ? null : ['about' => $code] + ($isFound ? [] : ['found' => false]) + $read;
                }
            }
            return $this->readGroup($node, $catalog, $fields, $type);
        }
        $code = (string) ($node['attribute'] ?? '');
        $operator = array_search($node['operator'] ?? '', self::OPERATORS, true);
        $value = $node['value'] ?? '';
        if ($operator === false || (!is_scalar($value) && !is_array($value))) {
            return null;
        }
        $isVariable = ($node['type'] ?? '') === CompareValue::class;
        if (!$isVariable && ($fields[$code]['type'] ?? null) !== ($node['type'] ?? '')) {
            return null;
        }
        return ['field' => $isVariable ? $code : self::RECORD . $code, 'op' => $operator, 'value' => $value];
    }
}
