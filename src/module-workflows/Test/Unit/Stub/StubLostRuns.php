<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Queue\LostRuns;

class StubLostRuns extends LostRuns
{
    public int $sweeps = 0;

    public function __construct()
    {
    }

    public function deliverAgain(): void
    {
        $this->sweeps++;
    }
}
