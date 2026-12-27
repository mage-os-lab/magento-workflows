<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Model;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CallbackPool
{
    private static array $commitCallbacks = [];

    public static function attach(string $hashKey, $callback): void
    {
        self::$commitCallbacks[$hashKey][] = $callback;
    }

    public static function get(string $hashKey): array
    {
        $callbacks = self::$commitCallbacks[$hashKey] ?? [];
        unset(self::$commitCallbacks[$hashKey]);
        return $callbacks;
    }

    public static function clear(string $hashKey): void
    {
        self::$commitCallbacks[$hashKey] = [];
    }
}
