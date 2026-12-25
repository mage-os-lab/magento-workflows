<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\Lock\LockManagerInterface;

class StubLockManager implements LockManagerInterface
{
    /** @var string[] */
    public array $locked = [];

    public function lock(string $name, int $timeout = -1): bool
    {
        if ($this->isLocked($name)) {
            return false;
        }
        $this->locked[] = $name;
        return true;
    }

    public function unlock(string $name): bool
    {
        $this->locked = array_values(array_diff($this->locked, [$name]));
        return true;
    }

    public function isLocked(string $name): bool
    {
        return in_array($name, $this->locked, true);
    }
}
