<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Engine\CircuitBreaker;

/**
 * Notes what the engine reports instead of counting it.
 */
class RecordingCircuitBreaker extends CircuitBreaker
{
    /** @var string[] errors of failed runs, "ok" for a run that worked */
    public array $runs = [];

    public function __construct()
    {
    }

    public function recordFailure(WorkflowExecutionInterface $execution, string $error, ?string $stepKey = null): void
    {
        $this->runs[] = trim($stepKey . ': ' . $error, ': ');
    }

    public function recordSuccess(int $workflowId): void
    {
        $this->runs[] = 'ok';
    }
}
