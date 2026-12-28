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
        $run = new LoopRun(
            $execution,
            $ctx,
            $definition,
            $stepKey,
            $entityType,
            \Closure::fromCallable($runStep),
            \Closure::fromCallable($endsRun),
            time() + $this->secondsPerMessage
        );
        $next = $this->walk($run, $stepKey, $step);
        if ($run->stopped) {
            $this->runState->complete($execution, $ctx);
        } elseif ($run->error !== null) {
            $this->runState->fail($execution, $run->failedStep, $run->error, $ctx, false, $run->onPurpose);
        }
        return $next;
    }

    /**
     * A nested loop's own row belongs to its outer item. Its body rows
     * have both positions, so two orders can each have a first line.
     *
     * @param array<string, mixed> $step
     */
    private function walk(LoopRun $run, string $stepKey, array $step, bool $resume = true): string|false|null
    {
        $execution = $run->execution;
        $ctx = $run->context;
        $parent = $ctx->getIteration();
        $list = $this->loopItems->getItems($step, $ctx, $run->entityType);
        $loopSteps = $run->definition->getLoopSteps($stepKey);
        $count = count($list['items']);
        // A new child has no progress to fetch. Only a running row can be resuming.
        $last = $resume && $loopSteps !== [] ? $this->stepRows->findLastItem($execution, $loopSteps, $parent) : null;
        $entries = [];
        if ($parent === null && $last !== null) {
            foreach ($loopSteps as $key) {
                $body = $run->definition->getStepEdges($key)['body'] ?? null;
                if ($body !== null) {
                    $entries[] = $body;
                }
            }
        }
        if ($parent === null) {
            $run->budget = new LoopBudget($this->loopItems->limit(), $this->stepRows->nestedItemCount($execution, $entries));
        }
        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_RUNNING,
            'error' => null,
            'claimed_at' => StepRows::now(),
        ] + ($last === null ? ['started_at' => StepRows::now()] : []), $parent);

        $execution->setCurrentStep($run->root);
        if (isset($list['error'])) {
            $this->stepRows->fail($execution, $stepKey, $list['error'], [], $parent);
            return $run->fail($stepKey, $list['error']);
        }
        if ($parent !== null && $loopSteps !== []) {
            // Reserve this list before its first side effect. A resumed item is already counted.
            $error = $run->budget->reserve(max(0, $list['total'] - ($last === null ? 0 : $last + 1)));
            if ($error !== null) {
                $this->stepRows->fail($execution, $stepKey, $error, [], $parent);
                return $run->fail($stepKey, $error);
            }
        }

        for ($index = (int) $last; $loopSteps !== [] && $index < $count; $index++) {
            if (!$this->runState->save($execution)) {
                return false;
            }
            $done = $index === $last ? $this->stepRows->getItem($execution, $loopSteps, $index, $parent) : [];
            $ctx->enterItem($index, $list['items'][$index]);
            try {
                $goOn = $this->runItem($run, $stepKey, $done);
            } finally {
                $ctx->leaveItem($loopSteps);
                $execution->setCurrentStep($run->root);
            }
            if (!$goOn) {
                if ($run->stopped) {
                    $this->finish($execution, $stepKey, $loopSteps, $index + 1, parent: $parent);
                } elseif ($run->error !== null) {
                    $this->stepRows->fail($execution, $stepKey, $run->error, [], $parent);
                }
                return false;
            }
            // Keep the most recent item for replay until a later one finishes.
            $this->stepRows->shortenItem($execution, $loopSteps, $index - 1, $parent);
            if (($index + 1) % self::ITEMS_PER_CACHE_CLEAN === 0) {
                $this->entityCacheCleaner->clean();
            }
            if ($index + 1 < $count && $index !== $last && time() >= $run->handOverAt) {
                $this->publisher->publish(ResumeSweeper::TOPIC_EXECUTE, (string) $execution->getExecutionId());
                return false;
            }
        }

        $output = $this->finish($execution, $stepKey, $loopSteps, $count, $list['total'], $list['message'], $parent);
        $this->stepRows->shortenItem($execution, $loopSteps, $count - 1, $parent);
        $ctx->setStepOutput($stepKey, $output);
        if ($parent === null) {
            $this->runState->save($execution, $ctx);
            if ($output['failed'] > 0) {
                $this->eventManager->dispatch('workflow_execution_items_failed', [
                    'execution' => $execution,
                    'step_key' => $output['errors'][0]['step'],
                    'error' => RunState::describeFailedItems($output),
                ]);
            }
        }
        return $run->definition->getStepEdges($stepKey)['next'];
    }

    /**
     * Replay completed steps of an interrupted item from their rows. A
     * running inner loop resumes from its own last child, never from zero.
     *
     * @param array<string, array{status: string, result: ?string}> $doneRows
     */
    private function runItem(LoopRun $run, string $loopKey, array $doneRows): bool
    {
        $execution = $run->execution;
        $ctx = $run->context;
        $definition = $run->definition;
        $stepKey = $definition->getStepEdges($loopKey)['body'];
        $visited = [];
        while ($stepKey !== null) {
            $step = $definition->getStep($stepKey);
            $execution->setCurrentStep($stepKey);
            $status = $doneRows[$stepKey]['status'] ?? null;
            $parent = $ctx->getParentIteration();
            $iteration = (int) $ctx->getIteration();
            $nested = $step['type'] === Definition::STEP_FOREACH;
            if (isset($visited[$stepKey]) || !in_array($step['type'], Definition::LOOP_STEP_TYPES, true)
                || ($nested && $parent !== null)
            ) {
                $error = (string) __('This step can\'t be used inside a loop.');
                $this->stepRows->fail($execution, $stepKey, $error, [], $iteration, $parent);
                return $run->fail($stepKey, $error);
            }
            $visited[$stepKey] = true;

            if ($status === WorkflowExecutionStepInterface::STATUS_COMPLETE) {
                $next = $this->replay($ctx, $definition, $stepKey, $step, $doneRows[$stepKey]['result']);
            } elseif ($nested) {
                $next = $this->walk($run, $stepKey, $step, $status !== null);
                if ($next === false) {
                    return false;
                }
            } elseif ($status === WorkflowExecutionStepInterface::STATUS_FAILED) {
                $next = false;
            } else {
                $this->stepRows->save($execution, $stepKey, [
                    'status' => WorkflowExecutionStepInterface::STATUS_RUNNING,
                    'started_at' => StepRows::now(),
                ], $iteration, $parent);
                $next = ($run->runStep)($stepKey, $step);
            }

            if ($step['type'] === Definition::STEP_STOP) {
                $run->stopped = true;
                return false;
            }
            if ($next === false) {
                if (!($run->endsRun)($step)) {
                    return true;
                }
                $row = $this->stepRows->getItem($execution, [$stepKey], $iteration, $parent)[$stepKey] ?? [];
                return $run->fail($stepKey, (string) ($row['error'] ?? ''), true);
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
            case Definition::STEP_FOREACH:
            case Definition::STEP_ACTION:
                $ctx->setStepOutput($stepKey, (array) ($result['output'] ?? []));
        }
        return $edges['next'] ?? null;
    }

    /**
     * Close the loop's own row with what happened to its items
     *
     * @param string[] $loopSteps
     * @return array{count: int, succeeded: int, failed: int, total: int, errors: array<int|string, mixed>, message: ?string}
     */
    private function finish(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        array $loopSteps,
        int $count,
        ?int $total = null,
        ?string $message = null,
        ?int $parent = null
    ): array {
        $failedRows = $this->stepRows->getFailedItems($execution, $loopSteps, $parent);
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
        ], $parent);
        return $output;
    }
}
