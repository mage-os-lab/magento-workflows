<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;

/**
 * For each: the steps from "body" run once per item, one after the other, then the run continues at "next". An item
 * that fails doesn't stop the others; the loop's output counts the failures.
 *
 * current_step stays on the loop and every step of every item has its own row, so those rows are the progress. A run
 * that was interrupted looks up the last item, skips the steps of it that are done and carries on.
 */
class LoopRunner
{
    /** Loaded orders and products add up over many items */
    private const ITEMS_PER_CACHE_CLEAN = 25;

    private const ERRORS_SHOWN = 20;

    /**
     * @param int $secondsPerMessage A long loop hands over to a new queue message after this time. RabbitMQ
     *     takes a message back after 30 minutes, and other runs get their turn.
     */
    public function __construct(
        private readonly LoopItems $loopItems,
        private readonly StepRows $stepRows,
        private readonly RunState $runState,
        private readonly PublisherInterface $publisher,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly ManagerInterface $eventManager,
        private readonly int $secondsPerMessage = 300
    ) {
    }

    /**
     * @param array<string, mixed> $step
     * @param callable(string, array<string, mixed>): (string|false|null) $runStep runs one step for the current item:
     *     the next step, null when the item is done, false when it failed
     * @param callable(array<string, mixed>): bool $endsRun whether the whole run ends when this step fails
     * @return string|false|null next step, null for graph end, false when this message is done
     */
    public function run(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        Definition $definition,
        string $stepKey,
        array $step,
        string $entityType,
        callable $runStep,
        callable $endsRun
    ): string|false|null {
        $list = $this->loopItems->getItems($step, $ctx, $entityType);
        $loopSteps = $definition->getLoopSteps($stepKey);
        $count = count($list['items']);

        $lastItem = $loopSteps === [] ? null : $this->stepRows->findLastItem($execution, $loopSteps);
        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_RUNNING,
            'error' => null,
            'claimed_at' => StepRows::now(),
        ] + ($lastItem === null ? ['started_at' => StepRows::now()] : []));

        $handOverAt = time() + $this->secondsPerMessage;
        for ($index = (int) $lastItem; $loopSteps !== [] && $index < $count; $index++) {
            if (!$this->runState->save($execution)) {
                return false;
            }
            $doneRows = $index === $lastItem ? $this->stepRows->getItem($execution, $loopSteps, $index) : [];
            $ctx->enterItem($index, $list['items'][$index]);
            try {
                $goOn = $this->runItem($execution, $ctx, $definition, $stepKey, $doneRows, $runStep, $endsRun);
            } finally {
                $ctx->leaveItem($loopSteps);
                $execution->setCurrentStep($stepKey);
            }
            if (!$goOn) {
                return false;
            }
            // The results of this one stay: a cancelled run may go on with it, and with a longer loop
            $this->stepRows->shortenItem($execution, $loopSteps, $index - 1);

            if (($index + 1) % self::ITEMS_PER_CACHE_CLEAN === 0) {
                $this->entityCacheCleaner->clean();
            }
            // Each message gets at least one item further
            if ($index + 1 < $count && $index !== $lastItem && time() >= $handOverAt) {
                $this->publisher->publish(ResumeSweeper::TOPIC_EXECUTE, (string) $execution->getExecutionId());
                return false;
            }
        }

        $output = $this->finish($execution, $stepKey, $loopSteps, $count, $list['total'], $list['message']);
        $this->stepRows->shortenItem($execution, $loopSteps, $count - 1);
        $ctx->setStepOutput($stepKey, $output);
        $this->runState->save($execution, $ctx);
        if ($output['failed'] > 0) {
            $this->eventManager->dispatch('workflow_execution_items_failed', [
                'execution' => $execution,
                'step_key' => $output['errors'][0]['step'],
                'error' => RunState::describeFailedItems($output),
            ]);
        }

        return $definition->getStepEdges($stepKey)['next'];
    }

    /**
     * One item. Steps found in $doneRows ran before an interruption: their
     * stored result is used instead of running them again.
     *
     * @param array<string, array{status: string, result: ?string}> $doneRows
     * @param callable(string, array<string, mixed>): (string|false|null) $runStep
     * @param callable(array<string, mixed>): bool $endsRun
     * @return bool false when the whole run is over
     */
    private function runItem(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        Definition $definition,
        string $loopKey,
        array $doneRows,
        callable $runStep,
        callable $endsRun
    ): bool {
        $stepKey = $definition->getStepEdges($loopKey)['body'];
        $visited = [];
        while ($stepKey !== null) {
            $step = $definition->getStep($stepKey);
            // Steps ask for the current one to build their dedupe key
            $execution->setCurrentStep($stepKey);
            $status = $doneRows[$stepKey]['status'] ?? null;

            if (isset($visited[$stepKey]) || !in_array($step['type'], Definition::LOOP_STEP_TYPES, true)) {
                // Saving refuses this; only a definition that never went through it gets here
                $error = (string) __('This step can\'t be used inside a loop.');
                $this->stepRows->fail($execution, $stepKey, $error, [], $ctx->getIteration());
                $this->endRun($execution, $ctx, $loopKey, $stepKey, $error);
                return false;
            }
            $visited[$stepKey] = true;

            if ($status === WorkflowExecutionStepInterface::STATUS_COMPLETE) {
                $next = $this->replay($ctx, $definition, $stepKey, $step, $doneRows[$stepKey]['result']);
            } elseif ($status === WorkflowExecutionStepInterface::STATUS_FAILED) {
                $next = false;
            } else {
                $this->stepRows->save($execution, $stepKey, [
                    'status' => WorkflowExecutionStepInterface::STATUS_RUNNING,
                    'started_at' => StepRows::now(),
                ], $ctx->getIteration());
                $next = $runStep($stepKey, $step);
            }

            if ($step['type'] === Definition::STEP_STOP) {
                $execution->setCurrentStep($loopKey);
                $this->finish(
                    $execution,
                    $loopKey,
                    $definition->getLoopSteps($loopKey),
                    (int) $ctx->getIteration() + 1
                );
                $this->runState->complete($execution, $ctx);
                return false;
            }
            if ($next === false) {
                if (!$endsRun($step)) {
                    return true;
                }
                $row = $this->stepRows->getItem($execution, [$stepKey], (int) $ctx->getIteration())[$stepKey] ?? [];
                $this->endRun($execution, $ctx, $loopKey, $stepKey, (string) ($row['error'] ?? ''), true);
                return false;
            }
            $stepKey = $next;
        }
        return true;
    }

    /**
     * What a finished step decided, read from its row
     *
     * @param array<string, mixed> $step
     */
    private function replay(
        ExecutionContext $ctx,
        Definition $definition,
        string $stepKey,
        array $step,
        ?string $resultJson
    ): ?string {
        $result = json_decode((string) $resultJson, true);
        $edges = $definition->getStepEdges($stepKey);
        switch ($step['type']) {
            case Definition::STEP_BRANCH:
                return $edges[($result['result'] ?? false) ? 'on_true' : 'on_false'];
            case Definition::STEP_SWITCH:
                return $edges[isset($result['matched']) ? 'case:' . $result['matched'] : 'default'] ?? null;
            case Definition::STEP_ACTION:
                $ctx->setStepOutput($stepKey, (array) ($result['output'] ?? []));
        }
        return $edges['next'] ?? null;
    }

    /**
     * @param bool $onPurpose the workflow itself ended the run as failed
     */
    private function endRun(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        string $loopKey,
        string $stepKey,
        string $error,
        bool $onPurpose = false
    ): void {
        $execution->setCurrentStep($loopKey);
        $this->stepRows->save($execution, $loopKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_FAILED,
            'error' => $error,
            'finished_at' => StepRows::now(),
        ]);
        $this->runState->fail($execution, $stepKey, $error, $ctx, false, $onPurpose);
    }

    /**
     * Close the loop's own row with what happened to its items
     *
     * @param string[] $loopSteps
     * @return array{count: int, succeeded: int, failed: int, total: int, errors: array, message: ?string}
     */
    private function finish(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        array $loopSteps,
        int $count,
        ?int $total = null,
        ?string $message = null
    ): array {
        $failedRows = $this->stepRows->getFailedItems($execution, $loopSteps);
        $output = [
            'count' => $count,
            'succeeded' => $count - count($failedRows),
            'failed' => count($failedRows),
            'total' => $total ?? $count,
            'errors' => array_map(
                static fn (array $row): array => [
                    'item' => (int) $row['iteration'] + 1,
                    'step' => (string) $row['step_key'],
                    'error' => (string) $row['error'],
                ],
                array_slice($failedRows, 0, self::ERRORS_SHOWN)
            ),
            'message' => $message,
        ];
        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
            'result' => StepRows::encode(['status' => ActionResultInterface::STATUS_SUCCESS, 'output' => $output]),
            'finished_at' => StepRows::now(),
        ]);
        return $output;
    }
}
