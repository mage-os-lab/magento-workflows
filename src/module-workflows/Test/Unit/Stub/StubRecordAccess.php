<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Lookup\RecordAccess;

/**
 * Lets a test see every type of record, none, or all but the named ones
 */
class StubRecordAccess extends RecordAccess
{
    /**
     * @param string[] $denied
     */
    public function __construct(private readonly bool $allowed = true, private readonly array $denied = [])
    {
    }

    public function isAllowed(string $entityType): bool
    {
        return $this->allowed && !in_array($entityType, $this->denied, true);
    }

    public function hasPermission(string $resource): bool
    {
        return $this->isAllowed($resource);
    }

    public function isEverythingAllowed(): bool
    {
        return $this->allowed && $this->denied === [];
    }
}
