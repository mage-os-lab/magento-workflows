<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\ExecutionContext;

/**
 * One delivery of an outer loop. Both levels share the time slice and all
 * inner lists together get one item limit. Never kept on the shared runner.
 */
class LoopRun
{
    public LoopBudget $budget;
    public bool $stopped = false;
    public ?string $failedStep = null;
    public ?string $error = null;
    public bool $onPurpose = false;

    /**
     * @param \Closure(string, array<string, mixed>): (string|false|null) $runStep
     * @param \Closure(array<string, mixed>): bool $endsRun
     */
    public function __construct(
        public readonly WorkflowExecutionInterface $execution,
        public readonly ExecutionContext $context,
        public readonly Definition $definition,
        public readonly string $root,
        public readonly string $entityType,
        public readonly \Closure $runStep,
        public readonly \Closure $endsRun,
        public readonly int $handOverAt
    ) {
    }

    /**
     * Unwind both levels before persisting the final context.
     *
     * @return false
     */
    public function fail(string $step, string $error, bool $onPurpose = false): bool
    {
        $this->failedStep = $step;
        $this->error = $error;
        $this->onPurpose = $onPurpose;
        return false;
    }
}
