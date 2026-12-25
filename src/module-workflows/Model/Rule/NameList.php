<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

/**
 * Compares a list of names, such as the tags of an order, with the names in a
 * condition. Both are lists or texts with commas. Upper and lower case are the same.
 */
class NameList
{
    /** Input type of such a condition, see AggregateProviderInterface::getAttributeMetadata() */
    public const INPUT_TYPE = 'tags';

    public const ANY = '()';
    public const ALL = '{}';
    public const NONE = '!()';

    /**
     * @return array<string, \Magento\Framework\Phrase>
     */
    public static function getOperators(): array
    {
        return [
            self::ANY => __('contains any of'),
            self::ALL => __('contains all of'),
            self::NONE => __('contains none of'),
        ];
    }

    public static function matches(mixed $actual, string $operator, mixed $expected): bool
    {
        $expected = self::parse($expected);
        $found = array_intersect($expected, self::parse($actual));

        return $expected !== [] && match ($operator) {
            self::ANY => $found !== [],
            self::ALL => count($found) === count($expected),
            self::NONE => $found === [],
            default => false,
        };
    }

    /**
     * @return string[] in lower case, without empty ones and duplicates
     */
    public static function parse(mixed $names): array
    {
        $names = is_array($names) ? $names : explode(',', is_scalar($names) ? (string) $names : '');
        $names = array_map(
            static fn (mixed $name): string => is_scalar($name) ? mb_strtolower(trim((string) $name)) : '',
            $names
        );
        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }
}
