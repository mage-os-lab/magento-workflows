<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Aggregation\MembershipEvaluatorInterface;

/**
 * Every record belongs into the digest
 */
class StubMembership implements MembershipEvaluatorInterface
{
    public function matches(WorkflowInterface $workflow, array $flatItem): bool
    {
        return true;
    }
}
