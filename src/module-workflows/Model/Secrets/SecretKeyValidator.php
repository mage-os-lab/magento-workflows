<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

/**
 * Whether {{ secrets.<name> }} can find a secret of this name
 */
class SecretKeyValidator
{
    private const PATTERN = '/^[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*$/';

    /**
     * Human-readable description of the allowed shape, for error messages.
     */
    public const DESCRIPTION =
        'letters, digits, underscore, and hyphen, with optional dot-separated segments '
        . '(e.g. "fraud_hmac" or "api.stripe-key")';

    public function isValid(string $key): bool
    {
        return $key !== '' && preg_match(self::PATTERN, $key) === 1;
    }
}
