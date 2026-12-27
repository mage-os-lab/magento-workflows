<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

/**
 * All inner lists share one limit. Reject the next list before starting it
 * so the last order is never only partly processed because of this cap.
 */
class LoopBudget
{
    public function __construct(private readonly int $limit, private int $used = 0)
    {
    }

    public function reserve(int $items): ?string
    {
        $this->used += $items;
        if ($this->used <= $this->limit) {
            return null;
        }
        return (string) __('The inner loops would exceed %1 items in total. Use a smaller list.', $this->limit);
    }
}
