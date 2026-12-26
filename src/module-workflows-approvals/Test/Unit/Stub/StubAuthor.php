<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Stub;

use MageOS\Workflows\Model\Lifecycle\Author;

class StubAuthor extends Author
{
    public function __construct()
    {
    }

    public function getFullName(int $userId): string
    {
        return 'Demo Admin ' . $userId;
    }
}
