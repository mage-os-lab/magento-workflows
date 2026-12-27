<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\ResourceModel;

use MageOS\Workflows\Model\ResourceModel\WorkflowTags;
use PHPUnit\Framework\TestCase;

class WorkflowTagsTest extends TestCase
{
    public function testCleansUpWhatWasTyped(): void
    {
        $this->assertSame(
            ['Orders', 'very important', 'Grüße'],
            WorkflowTags::normalize([' Orders', 'very   important ', '', 'ORDERS', ' ', 'Grüße', 'grüße'])
        );
    }

    public function testLimitsLengthAndNumber(): void
    {
        $this->assertSame([str_repeat('ü', 64)], WorkflowTags::normalize([str_repeat('ü', 90)]));
        $this->assertCount(20, WorkflowTags::normalize(range('a', 'z')));
    }
}
