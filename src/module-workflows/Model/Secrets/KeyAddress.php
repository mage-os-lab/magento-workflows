<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Text\Parser;

/**
 * A step that sends a stored key names the server itself: variables are fine
 * behind it. A stored key may contain the server, too.
 */
class KeyAddress
{
    private const STORED = '/\{\{-?\s*secrets\.[\w.\-]+\s*-?\}\}/';
    private const FIXED_SERVER = '~^\s*https?://[^\s/?#\\\\]+[/?#]~i';

    /**
     * @param array<string, mixed> $config with its placeholders
     */
    public static function isOpen(ActionInterface $action, array $config): bool
    {
        $types = $action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes() : [];
        foreach (array_keys($types, ConfigFieldTypesInterface::ADDRESS, true) as $field) {
            $address = $config[$field] ?? null;
            if (is_string($address) && !self::hasFixedServer($address)) {
                return self::usesKey($action, $config);
            }
        }
        return false;
    }

    private static function hasFixedServer(string $address): bool
    {
        $address = (string) preg_replace(self::STORED, 'stored', $address);
        if (str_starts_with(ltrim($address), 'stored')) {
            $address = 'https://' . ltrim($address);
        }
        $start = strcspn($address, '{');

        return $start === strlen($address) || preg_match(self::FIXED_SERVER, substr($address, 0, $start)) === 1;
    }

    /**
     * @param array<int|string, mixed> $config
     */
    private static function usesKey(ActionInterface $action, array $config): bool
    {
        foreach ($action instanceof ActionMetadataInterface ? $action->getConfigForm() : [] as $field) {
            if (($field['type'] ?? '') === 'secret' && !in_array($config[$field['name']] ?? '', ['', null], true)) {
                return true;
            }
        }
        $uses = false;
        array_walk_recursive($config, static function (mixed $value) use (&$uses): void {
            $uses = $uses || is_string($value) && Parser::usesSecrets($value);
        });
        return $uses;
    }
}
