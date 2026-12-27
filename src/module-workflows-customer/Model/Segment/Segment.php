<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\Exception\LocalizedException;

/**
 * An immutable website-specific definition. Creating a variant never retargets a live workflow.
 */
class Segment
{
    public const MAX_RULES = 20;
    private const OPERATORS = [
        'orders' => ['gte', 'lte', 'eq'],
        'spent' => ['gte', 'lte', 'eq'],
        'registered' => ['within', 'before'],
        'last_order' => ['within', 'before', 'never'],
        'group' => ['eq'],
        'country' => ['eq'],
        'birthday' => ['today'],
    ];

    /** @var list<array{field: string, operator: string, value: string}> */
    public readonly array $rules;

    /**
     * @param array<mixed> $rules
     * @throws LocalizedException
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly int $websiteId,
        public readonly string $currency,
        public readonly string $match,
        array $rules
    ) {
        $this->rules = self::normalizeRules($match, $rules);
    }

    /**
     * The same constraints apply to a suggestion before a website has been selected.
     *
     * @param array<mixed> $rules
     * @return list<array{field: string, operator: string, value: string}>
     * @throws LocalizedException
     */
    public static function normalizeRules(string $match, array $rules): array
    {
        if (!in_array($match, ['all', 'any'], true) || !array_is_list($rules)
            || $rules === [] || count($rules) > self::MAX_RULES
        ) {
            throw new LocalizedException(__('Choose between 1 and %1 segment conditions.', self::MAX_RULES));
        }
        return array_map(self::rule(...), $rules);
    }

    /**
     * @return array{field: string, operator: string, value: string}
     * @throws LocalizedException
     */
    private static function rule(mixed $row): array
    {
        $field = $row['field'] ?? null;
        $operator = $row['operator'] ?? null;
        $value = $row['value'] ?? '';
        if (!is_array($row) || !is_string($field) || !is_string($operator)
            || !in_array($operator, self::OPERATORS[$field] ?? [], true)
            || (!is_string($value) && !is_int($value))
        ) {
            throw new LocalizedException(__('Choose a field and a comparison for each condition.'));
        }
        $value = trim((string) $value);
        $valid = match (true) {
            $operator === 'today', $operator === 'never' => $value === '',
            $field === 'spent' => preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $value) === 1,
            $field === 'country' => preg_match('/^[A-Z]{2}$/D', $value) === 1,
            $field === 'orders' => preg_match('/^\d{1,9}$/D', $value) === 1,
            $field === 'group' => preg_match('/^[1-9]\d{0,8}$/D', $value) === 1,
            default => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 36500,
        };
        if (!$valid) {
            throw new LocalizedException(__('Check the value of the segment condition.'));
        }

        return ['field' => $field, 'operator' => $operator, 'value' => $value];
    }

    public function uses(string ...$fields): bool
    {
        return array_intersect($fields, array_column($this->rules, 'field')) !== [];
    }
}
