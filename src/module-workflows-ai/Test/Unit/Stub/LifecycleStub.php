<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Validation\ValidationMessage;

/**
 * Finds what the test prepared, once for each check
 */
class LifecycleStub extends WorkflowLifecycle
{
    /**
     * @param array<int, ValidationMessage[]> $findings
     */
    public function __construct(public array $findings = [])
    {
    }

    public function check(array $fields): array
    {
        return array_shift($this->findings) ?? [];
    }
}
