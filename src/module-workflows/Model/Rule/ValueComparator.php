<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use MageOS\Workflows\Model\Text\ShopFormat;

/**
 * Compares two values of unknown type the way a merchant reads them: numbers
 * as numbers, dates as dates, everything else as text without regard to case.
 */
class ValueComparator
{
    private const DATE = '/^\d{4}-\d{2}-\d{2}(?<time>[ T]\d{2}:\d{2}.*)?$/';
    private const CODE = '/^(?:0\d+|\d+e\d+)$/i';
    private const RELATIVE_DATE = '/^([+-])\s*(\d+)\s+(minute|hour|day|week|month|year)s?$/i';

    private readonly ShopFormat $shopFormat;

    /**
     * @param ShopFormat|null $shopFormat for the time zone of the shop, which decides about the day of a time
     */
    public function __construct(?ShopFormat $shopFormat = null)
    {
        $this->shopFormat = $shopFormat ?? new ShopFormat();
    }

    /**
     * @param mixed $actual a value of the run: text, number, list or null
     * @param string $operator one of == != > >= < <= {} !{} () !()
     */
    public function matches(mixed $actual, string $operator, string $expected): bool
    {
        if (str_starts_with($operator, '!')) {
            return !$this->matches($actual, $operator === '!=' ? '==' : substr($operator, 1), $expected);
        }
        if ($actual === null) {
            return false;
        }
        return match ($operator) {
            '{}' => is_array($actual)
                ? $this->listContains($actual, $expected)
                : $this->textContains($actual, $expected),
            '()' => $this->isOneOf($actual, $expected),
            '==' => !is_array($actual) && $this->isEqual($actual, $expected),
            '>' => $this->isOrdered($actual, $expected, [1]),
            '>=' => $this->isOrdered($actual, $expected, [0, 1]),
            '<' => $this->isOrdered($actual, $expected, [-1]),
            '<=' => $this->isOrdered($actual, $expected, [-1, 0]),
            default => false,
        };
    }

    /**
     * Nothing, an empty text or a list without items. Zero is a value.
     */
    public function isEmpty(mixed $value): bool
    {
        return $value === null || $value === []
            // The second one is how Magento says that a product has no image
            || (is_string($value) && in_array(trim($value), ['', 'no_selection'], true));
    }

    /**
     * @param int[] $allowed
     */
    private function isOrdered(mixed $actual, string $expected, array $allowed): bool
    {
        if (is_array($actual) || $this->isEmpty($actual) || $expected === '') {
            return false;
        }
        // "abc" is neither more nor less than 5
        return is_numeric($this->toText($actual)) === is_numeric($expected)
            && in_array($this->compare($actual, $expected), $allowed, true);
    }

    /**
     * SKUs and postcodes can look like numbers: "01067" isn't "1067", and "12E3" isn't "12000"
     */
    private function isEqual(mixed $actual, string $expected): bool
    {
        if (is_string($actual) && (preg_match(self::CODE, trim($actual)) || preg_match(self::CODE, trim($expected)))) {
            return mb_strtolower(trim($actual)) === mb_strtolower(trim($expected));
        }
        return $this->compare($actual, $expected) === 0;
    }

    /**
     * @return int -1, 0 or 1
     */
    private function compare(mixed $actual, string $expected): int
    {
        $actual = $this->toText($actual);
        $expected = trim($expected);
        if (is_numeric($actual) && is_numeric($expected)) {
            // Prices come with four decimals, calculated ones with float noise
            return round((float) $actual, 6) <=> round((float) $expected, 6);
        }
        $dates = $this->toComparableDates($actual, $expected);
        if ($dates !== null) {
            return $dates[0] <=> $dates[1];
        }
        return strcmp(mb_strtolower($actual), mb_strtolower($expected)) <=> 0;
    }

    /**
     * Both as days or both as moments, or null when they aren't dates. A date
     * without a time stands for the whole day in the shop.
     *
     * @return array{0: string, 1: string}|array{0: int, 1: int}|null
     */
    private function toComparableDates(string $actual, string $expected): ?array
    {
        if (!preg_match(self::DATE, $actual, $actualMatch)) {
            return null;
        }
        try {
            if (preg_match(self::RELATIVE_DATE, $expected, $relative)) {
                $expectedDate = $this->shopFormat->parseDate("{$relative[1]}{$relative[2]} {$relative[3]}");
                $wholeDay = false;
            } elseif (preg_match(self::DATE, $expected, $expectedMatch)) {
                $expectedDate = $this->shopFormat->parseDate($expected);
                $wholeDay = empty($expectedMatch['time']);
            } else {
                return null;
            }
            $actualDate = $this->shopFormat->parseDate($actual);
            return $wholeDay || empty($actualMatch['time'])
                ? [$actualDate->format('Y-m-d'), $expectedDate->format('Y-m-d')]
                : [$actualDate->getTimestamp(), $expectedDate->getTimestamp()];
        } catch (\Exception) {
            return null;
        }
    }

    private function textContains(mixed $actual, string $expected): bool
    {
        return $expected !== '' && mb_stripos($this->toText($actual), $expected) !== false;
    }

    /**
     * A list of records contains a value when any field of any record has it
     *
     * @param array<int|string, mixed> $list
     */
    private function listContains(array $list, string $expected): bool
    {
        foreach ($list as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $value) {
                if (is_scalar($value) && $expected !== '' && $this->isEqual($value, $expected)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function isOneOf(mixed $actual, string $expected): bool
    {
        foreach (explode(',', $expected) as $option) {
            $option = trim($option);
            if ($option !== '' && $this->matches($actual, is_array($actual) ? '{}' : '==', $option)) {
                return true;
            }
        }
        return false;
    }

    private function toText(mixed $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);
    }
}
