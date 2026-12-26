<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Model\RMA;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class StatusResolver
{
    public function getCodeById(int $statusId): ?string
    {
        return null;
    }

    public function getIdByCode(string $code): ?int
    {
        return null;
    }
}
