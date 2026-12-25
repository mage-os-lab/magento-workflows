<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Execution\ExecutionBuilder;

/**
 * Saves the run of a digest. It has no record of its own.
 */
class BatchExecutionFactory implements BatchExecutionFactoryInterface
{
    public function __construct(
        private readonly ExecutionBuilder $executionBuilder,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository
    ) {
    }

    /**
     * @inheritDoc
     */
    public function create(WorkflowInterface $workflow, array $batchContext, int $storeId): int
    {
        $execution = $this->executionBuilder->build($workflow, $batchContext, 0, $storeId);
        $execution->setTriggerType($workflow->getTriggerType());

        return (int) $this->executionRepository->save($execution)->getExecutionId();
    }
}
