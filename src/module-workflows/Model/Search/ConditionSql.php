<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Workflows\Model\Rule\NameList;
use MageOS\Workflows\Model\Rule\Operators;

/**
 * Turns a condition tree into an SQL condition. Field names and operators are
 * looked up, values are quoted: nothing from the tree gets into the SQL as it
 * is. Whatever can't be turned into SQL is an error, never left out.
 */
class ConditionSql
{
    /** Node types of the condition tree */
    public const TYPE_GROUP = 'search.group';
    public const TYPE_FIELD = 'search.field';

    private const MAX_DEPTH = 10;
    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const MOMENT = '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/';
    private const RELATIVE = '/^([+-])\s*(\d{1,5})\s+(minute|hour|day|week|month|year)s?$/i';

    private ?\DateTimeZone $zone = null;

    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * The clock that says when a day begins. The one of its first website if a
     * workflow is limited to websites, because its schedule follows that, too.
     *
     * @param int[] $websiteIds
     */
    public function getTimezone(array $websiteIds): \DateTimeZone
    {
        return new \DateTimeZone($websiteIds === []
            ? $this->timezone->getConfigTimezone()
            : $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_WEBSITE, (string) reset($websiteIds)));
    }

    /**
     * @param array<string, mixed> $tree {aggregator, value, conditions: [...]}
     * @param array<string, Field> $fields
     * @param \Closure(string): string $quote
     * @param \Closure(string): string $table adds the table prefix
     * @param bool $isCheck before a run the values of variables are unknown: only look at the rest
     * @param int[] $websiteIds of the workflow
     * @throws SearchException
     */
    public function build(
        array $tree,
        array $fields,
        \Closure $quote,
        \Closure $table,
        bool $isCheck = false,
        array $websiteIds = []
    ): string {
        $this->zone = $this->getTimezone($websiteIds);
        $sql = $this->group($tree, $fields, $quote, $table, $isCheck, 0);

        return Operators::isUnfinishedExclusion($tree) ? '1 = 0' : $sql;
    }

    /**
     * @param array<string, mixed> $tree
     * @return string[] codes of the fields that the conditions use
     */
    public function getUsedFields(array $tree): array
    {
        $codes = [];
        foreach ((array) ($tree['conditions'] ?? []) as $node) {
            array_push($codes, ...(isset($node['conditions'])
                ? $this->getUsedFields($node)
                : [(string) ($node['attribute'] ?? '')]));
        }
        return array_values(array_unique($codes));
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, Field> $fields
     */
    private function group(
        array $node,
        array $fields,
        \Closure $quote,
        \Closure $table,
        bool $isCheck,
        int $depth
    ): string {
        if ($depth > self::MAX_DEPTH) {
            throw new SearchException((string) __('The conditions are nested too deep.'));
        }
        $this->checkType($node, self::TYPE_GROUP);
        $aggregator = $node['aggregator'] ?? 'all';
        if (!in_array($aggregator, ['all', 'any'], true)) {
            throw new SearchException((string) __('The conditions are broken. Remove them and add them again.'));
        }
        $isExpected = (bool) ($node['value'] ?? true);
        $parts = [];
        foreach ((array) ($node['conditions'] ?? []) as $child) {
            if (!is_array($child)) {
                throw new SearchException((string) __('The conditions are broken. Remove them and add them again.'));
            }
            $isGroup = isset($child['conditions']) || isset($child['aggregator']);
            $sql = $isGroup
                ? $this->group($child, $fields, $quote, $table, $isCheck, $depth + 1)
                : $this->condition($child, $fields, $quote, $table, $isCheck);
            if ($isGroup && $this->getUsedFields($child) === []) {
                continue; // nobody has put anything into it, so it would match everything
            }
            $parts[] = $isExpected ? '(' . $sql . ')' : $this->not($sql);
        }
        return $parts === [] ? '1 = 1' : implode($aggregator === 'all' ? ' AND ' : ' OR ', $parts);
    }

    /**
     * Conditions of a workflow look at one loaded record. Some look the same
     * as a group here, but mean something else ("one item matches all of these").
     *
     * @param array<string, mixed> $node
     */
    private function checkType(array $node, string $expected): void
    {
        if (($node['type'] ?? $expected) !== $expected) {
            throw new SearchException((string) __('This kind of condition can\'t be used to search.'));
        }
    }

    /**
     * True also for rows without a value: "not equal to 5" includes "nothing"
     */
    private function not(string $sql): string
    {
        return 'NOT IFNULL((' . $sql . '), 0)';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, Field> $fields
     */
    private function condition(array $node, array $fields, \Closure $quote, \Closure $table, bool $isCheck): string
    {
        $this->checkType($node, self::TYPE_FIELD);
        $code = $node['attribute'] ?? '';
        $field = is_string($code) ? $fields[$code] ?? null : null;
        if ($field === null || !$field->isInSearch) {
            throw new SearchException((string) __(
                'You can\'t search by "%1" here. Choose another field.',
                is_string($code) && $code !== '' ? $code : (string) __('unknown')
            ));
        }
        $operator = $node['operator'] ?? '==';
        if (!in_array($operator, $field->getOperators(), true)) {
            throw new SearchException((string) __('"%1" can\'t be compared this way.', $field->label));
        }
        if ($field->sql !== null) {
            $names = NameList::parse($this->getValues($node['value'] ?? '', NameList::ANY, $field, $isCheck));
            return $names === [] ? '1 = 0' : ($field->sql)($operator, $names, $quote, $table);
        }

        $isNegative = str_starts_with($operator, '!');
        $operator = ['!=' => '==', '!{}' => '{}', '!()' => '()', '!empty' => 'empty'][$operator] ?? $operator;
        if ($operator === 'empty') {
            return $this->isEmpty($field, $table, $isNegative);
        }

        $values = $this->getValues($node['value'] ?? '', $operator, $field, $isCheck);
        if ($values === []) {
            return '1 = 0'; // comparing with nothing never matches, not even "is not"
        }
        $sql = $this->compare($field, $operator, $values, $quote);
        if ($field->related !== null) {
            $sql = $this->inRelated($field, $table, $sql);
        }
        return $isNegative ? $this->not($sql) : $sql;
    }

    private function inRelated(Field $field, \Closure $table, string $sql): string
    {
        ['of' => $of, 'table' => $name, 'id' => $id] = $field->related;
        return $of . ' IN (SELECT ' . $id . ' FROM ' . $table($name) . ' WHERE ' . $sql . ')';
    }

    private function isEmpty(Field $field, \Closure $table, bool $isNegative): string
    {
        if ($field->related !== null) {
            $sql = $this->inRelated($field, $table, '1 = 1');
            return $isNegative ? $sql : $this->not($sql);
        }
        $sql = $field->column . ' IS NULL';
        if (in_array($field->type, [Field::TEXT, Field::LIST, Field::SELECT], true)) {
            $sql .= ' OR ' . $field->column . " = ''";
        }
        return $isNegative ? 'NOT (' . $sql . ')' : $sql;
    }

    /**
     * @return string[]
     */
    private function getValues(mixed $value, string $operator, Field $field, bool $isCheck): array
    {
        if ($isCheck && preg_match('/\{\{|\{%/', (string) json_encode($value))) {
            return [match ($field->type) {
                Field::DATE, Field::DAY => 'today',
                default => '1',
            }];
        }
        $values = is_array($value) ? $value : ($operator === '()' ? explode(',', (string) $value) : [$value]);
        $values = array_map(static fn (mixed $one): string => is_scalar($one) ? trim((string) $one) : '', $values);
        $values = array_values(array_filter($values, static fn (string $one): bool => $one !== ''));
        if ($values === [] && $isCheck) {
            throw new SearchException((string) __('Enter a value for "%1".', $field->label));
        }
        return $values;
    }

    /**
     * @param string[] $values
     */
    private function compare(Field $field, string $operator, array $values, \Closure $quote): string
    {
        $column = $field->column;
        $value = $values[0];
        switch ($field->type) {
            case Field::NUMBER:
                foreach ($values as $number) {
                    if (!preg_match('/^-?\d{1,20}(\.\d{1,20})?$/', $number)) {
                        throw new SearchException((string) __('"%1" needs a number, not "%2".', $field->label, $number));
                    }
                }
                return $operator === '()'
                    ? $column . ' IN (' . implode(', ', $values) . ')'
                    : $column . ' ' . ($operator === '==' ? '=' : $operator) . ' ' . $value;
            case Field::DATE:
            case Field::DAY:
                return $this->compareDate($field, $operator, $value, $quote);
            case Field::BOOLEAN:
                return in_array(strtolower($value), ['0', 'no', 'false'], true)
                    ? $this->not($column . ' = 1')
                    : $column . ' = 1';
            case Field::LIST:
                return implode(' OR ', array_map(
                    static fn (string $one): string => 'FIND_IN_SET(' . $quote($one) . ', ' . $column . ')',
                    $values
                ));
        }
        return match ($operator) {
            '{}' => $column . ' LIKE ' . $quote('%' . addcslashes($value, '\\%_') . '%'),
            '()' => $column . ' IN (' . implode(', ', array_map($quote, $values)) . ')',
            default => $column . ' = ' . $quote($value),
        };
    }

    /**
     * A day without a time stands for the whole day in the time zone of the shop or website
     */
    private function compareDate(Field $field, string $operator, string $value, \Closure $quote): string
    {
        [$from, $isDay] = $this->parseDate($field, $value, $operator);
        $to = $isDay ? $from->modify('+1 day') : $from;
        $format = function (\DateTimeImmutable $date) use ($field, $isDay, $quote): string {
            return $quote($field->type === Field::DAY
                ? $date->format($isDay ? 'Y-m-d' : 'Y-m-d H:i:s')
                : $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        };
        $column = $field->column;
        return match (true) {
            $operator === '>=', $operator === '<' => "$column $operator " . $format($from),
            $operator === '>' => $column . ($isDay ? ' >= ' : ' > ') . $format($to),
            $operator === '<=' => $column . ($isDay ? ' < ' : ' <= ') . $format($to),
            $isDay => "$column >= " . $format($from) . " AND $column < " . $format($to),
            default => "$column = " . $format($from),
        };
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: bool} the moment and whether it means the whole day
     */
    private function parseDate(Field $field, string $value, string $operator): array
    {
        $zone = $this->zone;
        $isDay = in_array(strtolower($value), ['today', 'yesterday', 'tomorrow'], true) || preg_match(self::DAY, $value);
        try {
            if ($isDay) {
                $day = new \DateTimeImmutable($value, $zone);
                // PHP reads February 31 as March 3
                if (!preg_match(self::DAY, $value) || $day->format('Y-m-d') === $value) {
                    return [$day->setTime(0, 0), true];
                }
            }
            if (preg_match(self::RELATIVE, $value, $match)) {
                $date = new \DateTimeImmutable($match[1] . $match[2] . ' ' . $match[3], $zone);
                // "On the day a week ago" is a day, "in the last 24 hours" is not
                return $operator === '==' || $field->type === Field::DAY
                    ? [$date->setTime(0, 0), true]
                    : [$date, false];
            }
            // Dates of a run are in UTC
            if (strtolower($value) === 'now' || preg_match(self::MOMENT, $value)) {
                $moment = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
                // Check the input day before converting the time zone, which can legitimately change it.
                if (strtolower($value) === 'now' || $moment->format('Y-m-d') === substr($value, 0, 10)) {
                    return [$moment->setTimezone($zone), false];
                }
            }
        } catch (\Exception) {
            // Falls through to the message below: 2026-99-99 looks like a date
        }
        throw new SearchException((string) __(
            '"%1" needs a date like 2026-12-24, "today" or "-7 days", not "%2".',
            $field->label,
            $value
        ));
    }
}
