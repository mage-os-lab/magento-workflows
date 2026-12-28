<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

/**
 * A text of a template: a string, or one per language. resolve() takes the best there is.
 * isResolvable() says if there is one for this language or English.
 */
class LocalizedText
{
    /**
     * The canonical fallback a localized map must carry when the install locale
     * is absent — Magento's own default. A template author who provides only
     * non-default locales is flagged incompatible (a compat reason), not
     * silently rendered in whatever locale happened to sort first.
     */
    public const DEFAULT_LOCALE = 'en_US';

    /**
     * Lenient resolution for display: exact locale → language prefix →
     * DEFAULT_LOCALE → first entry. Returns '' only when the value is empty.
     * A text in the default language can be translated by a language package.
     */
    public static function resolve(mixed $value, string $locale = self::DEFAULT_LOCALE): string
    {
        if (is_string($value)) {
            return $value === '' ? '' : (string) __($value);
        }
        if (!is_array($value) || $value === []) {
            return '';
        }
        $picked = self::pick($value, $locale);
        if ($picked !== null) {
            return $picked === ($value[self::DEFAULT_LOCALE] ?? null) ? (string) __($picked) : $picked;
        }
        $first = reset($value);
        return is_string($first) ? $first : '';
    }

    /**
     * Strict presence test for the compat stage: a string always resolves; a
     * map must carry the requested locale, its language prefix, or the
     * canonical default.
     */
    public static function isResolvable(mixed $value, string $locale = self::DEFAULT_LOCALE): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }
        if (!is_array($value) || $value === []) {
            return false;
        }
        return self::pick($value, $locale) !== null;
    }

    /**
     * Exact locale, then its two-letter language prefix, then DEFAULT_LOCALE.
     *
     * @param array<string, string> $map
     */
    private static function pick(array $map, string $locale): ?string
    {
        if (isset($map[$locale]) && is_string($map[$locale])) {
            return $map[$locale];
        }
        $language = substr($locale, 0, 2);
        foreach ($map as $key => $text) {
            if (is_string($key) && is_string($text) && substr($key, 0, 2) === $language) {
                return $text;
            }
        }
        if (isset($map[self::DEFAULT_LOCALE]) && is_string($map[self::DEFAULT_LOCALE])) {
            return $map[self::DEFAULT_LOCALE];
        }
        return null;
    }
}
