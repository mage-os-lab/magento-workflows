<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Exception;

/**
 * More approvals are selected than the configuration allows. Nothing was decided.
 */
class MassDecideCapExceededException extends \RuntimeException
{
    public function __construct(private readonly int $selected, private readonly int $cap)
    {
        parent::__construct((string) __(
            'You can decide up to %1 approvals at a time, but %2 are selected. Select fewer and try again.',
            $cap,
            $selected
        ));
    }

    public function getSelected(): int
    {
        return $this->selected;
    }

    public function getCap(): int
    {
        return $this->cap;
    }
}
