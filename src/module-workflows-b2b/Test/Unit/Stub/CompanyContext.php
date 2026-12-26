<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Stub;

use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;

/**
 * The context of a run on the company with the given ID
 */
class CompanyContext extends ExecutionContext
{
    public function __construct(int $companyId = 7)
    {
        parent::__construct(new WorkflowExecutionStub('u', $companyId, 1), [], [], ['entity_type' => 'company']);
    }
}
