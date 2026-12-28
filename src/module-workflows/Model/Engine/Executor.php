<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;
use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\EndsRunInterface;
use MageOS\Workflows\Api\ExtendedRetryInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Execution\RunDetails;
use MageOS\Workflows\Model\Queue\RetryForDay;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\VariableResolver;
use Psr\Log\LoggerInterface;

/**
 * The graph walker (docs/08-execution-model.md).
 *
 * Crash safety: execution/step state is persisted BEFORE any side effect, so
 * consumer death mid-step means queue redelivery resumes from current_step.
 * Retryable step failures rethrow so the queue redelivers; terminal failures
 * fail the execution, which the circuit breaker counts.
 *
 * StepRows and RunState store what happened, LoopRunner walks through the items of a loop.
 */
class Executor
{
    /**
     * Hard iteration cap: definitions validate edges but not acyclicity
     */
    private const MAX_STEPS_PER_RUN = 1000;

    /** Characters of one value kept for the page of the run */
    private const MAX_INPUT_LENGTH = 5000;

    public const CONFIG_MAX_DELAY_DAYS = 'mageos_workflows/guards/max_delay_days';
    public const DEFAULT_MAX_DELAY_DAYS = 365;

    public const CONFIG_REDACT_SHADOW_SECRETS = 'mageos_workflows/simulation/redact_shadow_secrets';

    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly ConditionEvaluator $conditionEvaluator,
        private readonly ActionPool $actionPool,
        private readonly VariableResolver $variableResolver,
        private readonly LoggerInterface $logger,
        private readonly DelayCalculator $delayCalculator,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TriggerPayload $triggerPayload,
        private readonly WorkflowChain $workflowChain,
        private readonly VariableResolver $redactingVariableResolver,
        private readonly LoopItems $loopItems,
        private readonly RunDetails $runDetails,
        private readonly SecretMask $secretMask,
        private readonly FreshData $freshData,
        private readonly ChainGuard $chainGuard,
        private readonly StepRows $stepRows,
        private readonly RunState $runState,
        private readonly LoopRunner $loopRunner,
        private readonly ?ApprovalTaskManagerInterface $approvalTaskManager = null,
        private readonly ?SentEmails $sentEmails = null
    ) {
    }

    /**
     * Queue consumer entry point.
     *
     * @throws \Throwable a failure that may go away, for Queue\RetryLater
     */
    public function execute(int $executionId): void
    {
        try {
            $execution = $this->executionRepository->getById($executionId);
        } catch (NoSuchEntityException $e) {
            $this->logger->warning(sprintf('Workflow execution %d not found; message dropped', $executionId));
            return;
        }

        $status = $execution->getStatus();
        if (in_array($status, [
            WorkflowExecutionInterface::STATUS_COMPLETE,
            WorkflowExecutionInterface::STATUS_CANCELLED,
            WorkflowExecutionInterface::STATUS_FAILED,
            WorkflowExecutionInterface::STATUS_SKIPPED,
        ], true)) {
            return;
        }

        // Parked by a delay: only the resume path (which flips the status to
        // running first) may wake it. A redelivered execute message arriving
        // after the delay persisted must NOT walk past the delay early.
        if ($status === WorkflowExecutionInterface::STATUS_WAITING) {
            return;
        }
        // The same after the delay: a pending run with steps waits for its resume message.
        // Starting it from here would run everything a second time.
        if ($status === WorkflowExecutionInterface::STATUS_PENDING && $this->stepRows->exist($executionId)) {
            return;
        }

        $workflow = $this->loadWorkflow($execution->getWorkflowId());
        $simulation = $workflow !== null && $workflow->getStatus() === WorkflowInterface::STATUS_SHADOW;
        $ctx = $this->buildContext($execution, $simulation);

        $this->workflowChain->follow(
            [...(array) ($ctx->getWorkflow()['chain'] ?? []), $execution->getWorkflowId()],
            fn () => $this->run($execution, $workflow, $ctx),
            $ctx->getWorkflow()['root'] ?? null
        );
    }

    /**
     * @throws \Throwable retryable step failures escape so the queue redelivers
     */
    private function run(
        WorkflowExecutionInterface $execution,
        ?WorkflowInterface $workflow,
        ExecutionContext $ctx
    ): void {
        try {
            $definition = Definition::fromJson($execution->getDefinitionSnapshot());
        } catch (\InvalidArgumentException $e) {
            $this->runState->fail($execution, null, (string) __(
                'The steps of this workflow can\'t be read: %1',
                $e->getMessage()
            ));
            return;
        }

        $isFirstRun = $execution->getStatus() === WorkflowExecutionInterface::STATUS_PENDING;
        $currentKey = $execution->getCurrentStep();
        $entityType = $this->resolveEntityType($workflow, $ctx);
        $isGone = $this->triggerPayload->isRecordGone(
            $entityType,
            $execution->getEntityId(),
            $ctx->getTrigger(),
            !$isFirstRun
        );
        if ($isGone) {
            $this->endWithoutRecord(
                $execution,
                $ctx,
                (string) ($isFirstRun ? $definition->getEntryKey() : $currentKey)
            );
            return;
        }

        // Aggregated (batch) executions carry entity_id = 0: they have no single
        // entity to re-evaluate root conditions against, and membership was
        // already enforced per item at accumulation time. This entity_id=0
        // tolerance is the executor's ONLY batch-awareness — everything else
        // concentrates in save-time validation and the dispatch layer.
        if ($isFirstRun && $workflow !== null
            && ($execution->getEntityId() > 0 || $workflow->getEntityType() === WorkflowInterface::ENTITY_TYPE_NONE)
        ) {
            $payload = $ctx->getTrigger();
            $ctx->setTrigger($this->triggerPayload->complete(
                $workflow->getEntityType(),
                $execution->getEntityId(),
                $payload
            ));
            $ctx->setEventFields($this->triggerPayload->getEventFields(
                $workflow->getEntityType(),
                $execution->getEntityId(),
                $payload
            ));
            try {
                $matches = $this->conditionEvaluator->evaluate($workflow, $ctx);
                $this->storeConditionChecks($execution);
            } catch (\InvalidArgumentException $e) {
                // Broken conditions stay broken: retrying can't help
                $this->runState->fail($execution, null, $e->getMessage(), $ctx);
                return;
            }
            if (!$matches) {
                $this->runState->skip($execution, $ctx);
                return;
            }
            $root = $ctx->getWorkflow()['root'] ?? null;
            if ($root !== null && !$this->chainGuard->claim($execution, $root, $payload)) {
                // Two events of one chain came at the same time. The other run does the work.
                $this->runState->delete($execution);
                return;
            }
        }

        $isDigest = !empty($ctx->getTrigger()['batch']);
        if (!$isFirstRun || $isDigest) {
            $this->loadFreshData($execution, $ctx, $definition, $entityType, $workflow?->getTriggerRef());
            if ($isDigest && $ctx->getTrigger()['count'] === 0) {
                $this->endWithoutRecord($execution, $ctx, (string) $currentKey);
                return;
            }
        }
        if ($currentKey === null || $currentKey === '') {
            if (!$isFirstRun) {
                // Resumed past a trailing delay with no next step: nothing left to do
                $this->runState->complete($execution, $ctx);
                return;
            }
            $currentKey = $definition->getEntryKey();
        }

        if ($currentKey === null) {
            $this->runState->complete($execution, $ctx);
            return;
        }

        $execution->setStatus(WorkflowExecutionInterface::STATUS_RUNNING);
        $execution->setCurrentStep($currentKey);
        $this->runState->save($execution, $ctx);

        $this->walk($execution, $definition, $ctx, $workflow, $currentKey);
        if ($execution->getStatus() === WorkflowExecutionInterface::STATUS_CANCELLED) {
            $this->stepRows->closeOpen($execution);
        }
    }

    private function loadFreshData(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        Definition $definition,
        string $entityType,
        ?string $event
    ): void {
        $stepKey = (string) $execution->getCurrentStep();
        $step = $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [];
        $isLoop = ($step['type'] ?? null) === Definition::STEP_FOREACH;
        $lastItem = $isLoop
            ? $this->stepRows->findLastItem($execution, $definition->getLoopSteps($stepKey) ?: [''])
            : null;
        $pinnedLists = [];
        if ($lastItem !== null) {
            foreach ($definition->getLoopSteps($stepKey) as $key) {
                $inner = $definition->getStep($key);
                if (($inner['type'] ?? '') === Definition::STEP_FOREACH) {
                    $pinnedLists[] = trim((string) ($inner['list'] ?? ''));
                }
            }
        }
        $this->freshData->load(
            $ctx,
            $definition,
            $entityType,
            $event,
            $isLoop ? trim((string) ($step['list'] ?? '')) : '',
            $lastItem === null ? 0 : $lastItem + 1,
            $pinnedLists
        );
    }

    /**
     * The customer who gets an email in three days may be deleted by then.
     */
    private function endWithoutRecord(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        string $stepKey
    ): void {
        if ($stepKey !== '') {
            $this->stepRows->save($execution, $stepKey, [
                'status' => WorkflowExecutionStepInterface::STATUS_SKIPPED,
                'error' => (string) __('The record was deleted in the meantime, so the run ended here.'),
                'finished_at' => StepRows::now(),
            ]);
        }
        $this->runState->skip($execution, $ctx);
    }

    /**
     * End a run that nothing will finish any more
     */
    public function fail(int $executionId, string $error): void
    {
        $execution = $this->executionRepository->getById($executionId);
        if (!in_array($execution->getStatus(), [
            WorkflowExecutionInterface::STATUS_PENDING,
            WorkflowExecutionInterface::STATUS_RUNNING,
        ], true)) {
            return; // over already: the error came from something that reacts to the end of a run
        }
        $stepKey = $execution->getCurrentStep();
        if ($stepKey !== null && $stepKey !== '') {
            $this->stepRows->fail($execution, $stepKey, $error);
        }
        $this->runState->fail($execution, $stepKey, $error, null, false);
    }

    /**
     * @throws \Throwable
     */
    private function walk(
        WorkflowExecutionInterface $execution,
        Definition $definition,
        ExecutionContext $ctx,
        ?WorkflowInterface $workflow,
        string $currentKey
    ): void {
        $iterations = 0;

        while ($currentKey !== null) {
            if (++$iterations > self::MAX_STEPS_PER_RUN) {
                $this->runState->fail(
                    $execution,
                    $currentKey,
                    (string) __('The run was stopped after %1 steps, because it never came to an end.', self::MAX_STEPS_PER_RUN),
                    $ctx
                );
                return;
            }

            if (!$definition->hasStep($currentKey)) {
                $this->runState->fail(
                    $execution,
                    $currentKey,
                    (string) __('The next step is missing in this version of the workflow.'),
                    $ctx
                );
                return;
            }

            $step = $definition->getStep($currentKey);

            // State in DB before the side effect: crash here = clean redelivery
            $execution->setCurrentStep($currentKey);
            if (!$this->runState->save($execution, $ctx)) {
                return;
            }

            if ($step['type'] === Definition::STEP_FOREACH) {
                $currentKey = $this->loopRunner->run(
                    $execution,
                    $ctx,
                    $definition,
                    $currentKey,
                    $step,
                    $this->resolveEntityType($workflow, $ctx),
                    fn (string $itemKey, array $itemStep): string|false|null
                        => $this->runStepForItem($execution, $ctx, $workflow, $definition, $itemKey, $itemStep),
                    $this->endsRun(...)
                );
                if ($currentKey === false) {
                    return; // the run ended inside the loop, or carries on in a new message
                }
                continue;
            }

            $startedAt = $this->extendedRetryStart($execution, $currentKey, $step);
            $this->stepRows->save($execution, $currentKey, [
                'status' => WorkflowExecutionStepInterface::STATUS_RUNNING,
                'error' => null,
                'claimed_at' => StepRows::now(),
                'started_at' => $startedAt ?? StepRows::now(),
            ]);

            switch ($step['type']) {
                case Definition::STEP_ACTION:
                    $currentKey = $this->runActionStep($execution, $ctx, $definition, $currentKey, $step, $startedAt);
                    if ($currentKey === false) {
                        return; // execution failed terminally
                    }
                    break;

                case Definition::STEP_DELAY:
                    $this->runDelayStep($execution, $ctx, $definition, $currentKey, $step);
                    return; // message done; resumption is a separate delivery

                case Definition::STEP_WAIT:
                    $this->runWaitStep($execution, $ctx, $currentKey, $step);
                    return; // parked until the event fires or the timeout sweeps

                case Definition::STEP_APPROVAL:
                    $this->runApprovalStep($execution, $ctx, $currentKey, $step);
                    return; // parked until a decision arrives or the timeout sweeps

                case Definition::STEP_BRANCH:
                    try {
                        $currentKey = $this->runBranchStep($execution, $ctx, $workflow, $definition, $currentKey, $step);
                    } catch (\InvalidArgumentException $e) {
                        $this->stepRows->fail($execution, $currentKey, $e->getMessage());
                        $this->runState->fail($execution, $currentKey, $e->getMessage(), $ctx, false);
                        return;
                    }
                    break;

                case Definition::STEP_SWITCH:
                    try {
                        $currentKey = $this->runSwitchStep($execution, $ctx, $workflow, $definition, $currentKey, $step);
                    } catch (\InvalidArgumentException $e) {
                        $this->stepRows->fail($execution, $currentKey, $e->getMessage());
                        $this->runState->fail($execution, $currentKey, $e->getMessage(), $ctx, false);
                        return;
                    }
                    break;

                case Definition::STEP_STOP:
                default:
                    $this->stepRows->save($execution, $currentKey, [
                        'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
                        'finished_at' => StepRows::now(),
                    ]);
                    $this->runState->complete($execution, $ctx);
                    return;
            }
        }

        $this->runState->complete($execution, $ctx);
    }

    /**
     * No additional database read for the standard retry policy.
     *
     * @param array<string, mixed> $step
     */
    private function extendedRetryStart(WorkflowExecutionInterface $execution, string $key, array $step): ?string
    {
        if ($step['type'] !== Definition::STEP_ACTION
            || ($step['config'][ExtendedRetryInterface::RETRY_WINDOW] ?? null) !== ExtendedRetryInterface::RETRY_DAY
        ) {
            return null;
        }
        $code = (string) $step['action'];
        return $this->actionPool->has($code) && $this->actionPool->get($code) instanceof ExtendedRetryInterface
            ? $this->stepRows->retryStart($execution, $key)
            : null;
    }

    /**
     * @param array<string, mixed> $step
     * @return string|false|null next step key, null for graph end, false when the execution failed terminally
     * @throws \Throwable a failure that may go away, for Queue\RetryLater
     */
    private function runActionStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        Definition $definition,
        string $stepKey,
        array $step,
        ?string $startedAt
    ): string|false|null {
        $code = (string) $step['action'];
        $deadline = $startedAt === null ? null : strtotime($startedAt . ' UTC') + RetryForDay::SECONDS;
        if ($deadline !== null && time() >= $deadline) {
            $error = (string) __('The 24-hour retry period has ended. No further request was sent.');
            $this->stepRows->fail($execution, $stepKey, $error);
            $this->runState->fail($execution, $stepKey, $error, $ctx, false);
            return false;
        }

        if (!$this->actionPool->has($code)) {
            $error = ActionPool::describeMissing($code);
            $this->stepRows->fail($execution, $stepKey, $error);
            $this->runState->fail($execution, $stepKey, $error, $ctx, false);
            return false;
        }

        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $action = $this->actionPool->get($code);
        $this->storeInput($execution, $stepKey, $action, $config, $ctx);

        $this->secretMask->startStep();
        try {
            $config = $this->resolverFor($ctx)->resolveActionConfig($action, $config, $ctx);
            $result = $this->callAction($action, $code, $ctx, $config);
        } catch (TextException | MissingRecordException $e) {
            // Trying again can't repair a text or bring back a record
            $result = ActionResult::failure($e->getMessage());
        } catch (\Throwable $e) {
            // Uncaught action exception = retryable: park the step, redeliver
            $this->stepRows->save($execution, $stepKey, [
                'status' => WorkflowExecutionStepInterface::STATUS_PENDING,
                'error' => $e->getMessage(),
            ]);
            $this->runState->save($execution, $ctx);
            // The usual attempts are used up after a few hours, the 24 hours are not
            throw $deadline === null ? $e : new RetryForDay($e->getMessage(), $deadline, $e);
        }

        if ($result->isFailure()) {
            $error = $result->getError() ?? (string) __('This step didn\'t work, but gave no reason.');

            if ($result->isRetryable()) {
                $this->stepRows->save($execution, $stepKey, [
                    'status' => WorkflowExecutionStepInterface::STATUS_PENDING,
                    'error' => $error,
                ]);
                $this->runState->save($execution, $ctx);
                $message = sprintf(
                    'Retryable failure in step "%s" of execution %d: %s',
                    $stepKey,
                    (int) $execution->getExecutionId(),
                    $error
                );
                throw $deadline === null ? new \RuntimeException($message) : new RetryForDay($message, $deadline);
            }

            $this->stepRows->fail($execution, $stepKey, $error, $result->getOutput());
            $this->runState->fail($execution, $stepKey, $error, $ctx, false, $action instanceof EndsRunInterface);
            return false;
        }

        $this->completeActionStep($execution, $ctx, $stepKey, $result);

        return $definition->getStepEdges($stepKey)['next'];
    }

    private function completeActionStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        string $stepKey,
        ActionResultInterface $result
    ): void {
        $ctx->setStepOutput($stepKey, $result->getOutput());
        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
            'result' => StepRows::encode([
                'status' => $result->getStatus(),
                'output' => $result->getOutput(),
            ]),
            'finished_at' => StepRows::now(),
        ], $ctx->getIteration(), $ctx->getParentIteration());
        $this->saveProgress($execution, $ctx);
    }

    /**
     * Inside a loop the step rows are the progress. Writing the whole context
     * for every item as well would be slow with long lists.
     */
    private function saveProgress(WorkflowExecutionInterface $execution, ExecutionContext $ctx): void
    {
        if ($ctx->getIteration() === null) {
            $this->runState->save($execution, $ctx);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function callAction(
        ActionInterface $action,
        string $code,
        ExecutionContext $ctx,
        array $config
    ): ActionResultInterface {
        $execute = static fn (): ActionResultInterface => $action->execute($ctx, $config);
        $result = match (true) {
            !$ctx->isSimulation() => $this->sentEmails === null
                ? $execute()
                : $this->sentEmails->during($ctx, $execute),
            $action instanceof SimulateableActionInterface => $action->simulate($ctx, $config),
            default => ActionResult::success(['simulated' => true, 'note' => sprintf('would run %s', $code)]),
        };
        // Later steps and everyone who opens the run can read it
        return $this->secretMask->hideInResult($result);
    }

    /**
     * @param array<string, mixed> $step
     * @return string|false|null next step, null when the item is done, false when it failed
     */
    private function runStepForItem(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        ?WorkflowInterface $workflow,
        Definition $definition,
        string $stepKey,
        array $step
    ): string|false|null {
        try {
            switch ($step['type']) {
                case Definition::STEP_BRANCH:
                    return $this->runBranchStep($execution, $ctx, $workflow, $definition, $stepKey, $step);
                case Definition::STEP_SWITCH:
                    return $this->runSwitchStep($execution, $ctx, $workflow, $definition, $stepKey, $step);
                case Definition::STEP_STOP:
                    $this->stepRows->save($execution, $stepKey, [
                        'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
                        'finished_at' => StepRows::now(),
                    ], $ctx->getIteration(), $ctx->getParentIteration());
                    return null;
            }
        } catch (\InvalidArgumentException $e) {
            $this->stepRows->fail($execution, $stepKey, $e->getMessage(), [], $ctx->getIteration(), $ctx->getParentIteration());
            return false;
        }

        $code = (string) $step['action'];
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $result = $this->actionPool->has($code)
            ? $this->callActionForItem($code, $ctx, $config, $this->resolveEntityType($workflow, $ctx))
            : ActionResult::failure(ActionPool::describeMissing($code));
        if ($this->actionPool->has($code)
            && ($result->isFailure() || ($ctx->getIteration() < StepRows::LOOP_ITEMS_SHOWN
                && ($ctx->getParentIteration() ?? 0) < StepRows::LOOP_ITEMS_SHOWN))
        ) {
            $this->storeInput($execution, $stepKey, $this->actionPool->get($code), $config, $ctx);
        }
        if ($result->isFailure()) {
            $this->stepRows->fail(
                $execution,
                $stepKey,
                $result->getError() ?? (string) __('This step didn\'t work, but gave no reason.'),
                $result->getOutput(),
                $ctx->getIteration(),
                $ctx->getParentIteration()
            );
            return false;
        }
        $this->completeActionStep($execution, $ctx, $stepKey, $result);
        return $definition->getStepEdges($stepKey)['next'];
    }

    /**
     * A failure that may go away is tried once more right here: sending the
     * whole run back to the queue would hold up all the other items.
     *
     * @param array<string, mixed> $config
     */
    private function callActionForItem(
        string $code,
        ExecutionContext $ctx,
        array $config,
        string $entityType
    ): ActionResultInterface {
        $action = $this->actionPool->get($code);
        $this->secretMask->startStep();
        try {
            $config = $this->resolverFor($ctx)->resolveActionConfig($action, $config, $ctx);
            $types = $action instanceof ActionMetadataInterface ? $action->getApplicableEntities() : [];
            $ctx->setItemEntityId($this->loopItems->getRecordId(
                $types,
                $this->loopItems->itemFor($types, $ctx),
                $entityType
            ));
        } catch (MissingRecordException $e) {
            return ActionResult::skipped($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $triesLeft = 2;
        do {
            try {
                $result = $this->callAction($action, $code, $ctx, $config);
            } catch (MissingRecordException $e) {
                $result = ActionResult::skipped($e->getMessage());
            } catch (\Throwable $e) {
                $result = ActionResult::failure($e->getMessage(), true);
            }
        } while (--$triesLeft > 0 && $result->isFailure() && $result->isRetryable());
        $ctx->setItemEntityId(null);

        return $result;
    }

    /**
     * @param array<string, mixed> $step
     */
    private function endsRun(array $step): bool
    {
        $code = (string) ($step['action'] ?? '');
        return $this->actionPool->has($code) && $this->actionPool->get($code) instanceof EndsRunInterface;
    }

    /**
     * Delay: plain durations use absolute UTC arithmetic; the extras
     * (business_days, at) compute in the store timezone via DelayCalculator.
     * Step goes waiting with resume_at; execution goes waiting with
     * current_step = the step AFTER the delay so resumption walks straight into
     * it.
     *
     * @param array<string, mixed> $step
     */
    private function runDelayStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        Definition $definition,
        string $stepKey,
        array $step
    ): void {
        $resumeAt = $this->computeResumeAt(
            $execution,
            $stepKey,
            is_array($step['config'] ?? null) ? $step['config'] : []
        );

        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_WAITING,
            'resume_at' => $resumeAt,
        ]);

        $execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING);
        $execution->setWaitingFor(($step['config']['follow_changes'] ?? false)
            ? WorkflowExecutionInterface::WAITING_FOR_PUBLISHED
            : WorkflowExecutionInterface::WAITING_FOR_TIME);
        $execution->setCurrentStep($definition->getStepEdges($stepKey)['next']);
        $this->runState->save($execution, $ctx);
    }

    /**
     * Wait (schema v2): park until the configured event fires for this
     * execution's entity, or until the timeout sweeps. Unlike a delay,
     * current_step stays ON the wait step — the resume consumer routes to
     * on_event / on_timeout based on how the park ended (step row result
     * written by Dispatcher::resumeWaiting or the ResumeSweeper).
     *
     * @param array<string, mixed> $step
     */
    private function runWaitStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        string $stepKey,
        array $step
    ): void {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $timeoutAt = $this->computeResumeAt($execution, $stepKey, ['duration' => $config['timeout'] ?? 'PT0S']);

        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_WAITING,
            'resume_at' => $timeoutAt,
        ]);

        $execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING);
        $execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_EVENT);
        $execution->setCurrentStep($stepKey);
        $execution->setWaitingEvent((string) ($config['event'] ?? ''));
        $this->runState->save($execution, $ctx);
    }

    /**
     * Waits for a decision, like runWaitStep() for an event. The run stays on this step,
     * so ResumeConsumer can choose the way on. The approval itself belongs to the module
     * MageOS_WorkflowsApprovals.
     *
     * @param array<string, mixed> $step
     */
    private function runApprovalStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        string $stepKey,
        array $step
    ): void {
        if ($this->approvalTaskManager === null) {
            $error = (string) __(
                'The extension for approvals is switched off or was removed (%1). Switch it on again.',
                'MageOS_WorkflowsApprovals'
            );
            $this->stepRows->fail($execution, $stepKey, $error);
            $this->runState->fail($execution, $stepKey, $error, $ctx, false);
            return;
        }

        $config = is_array($step['config'] ?? null) ? $step['config'] : [];

        // The question stays the same even if the record changes before somebody decides
        try {
            $title = $this->resolverFor($ctx)->resolveMessage((string) ($config['title'] ?? ''), $ctx);
            $instructions = $this->resolverFor($ctx)->resolveMessage((string) ($config['instructions'] ?? ''), $ctx);
        } catch (TextException $e) {
            $this->stepRows->fail($execution, $stepKey, $e->getMessage());
            $this->runState->fail($execution, $stepKey, $e->getMessage(), $ctx, false);
            return;
        }
        $resumeAt = $this->computeResumeAt($execution, $stepKey, ['duration' => $config['timeout'] ?? 'PT0S']);
        $assigneeRole = isset($config['assignee_role']) && $config['assignee_role'] !== ''
            ? (string) $config['assignee_role']
            : null;

        $title = $this->secretMask->hide($title);
        $instructions = $this->secretMask->hide($instructions);

        // Before the run is stored. If that fails and the run is delivered again, it
        // finds this approval instead of a new one.
        $taskUuid = $this->approvalTaskManager->createTask(
            $execution,
            $stepKey,
            $title,
            $instructions,
            $resumeAt,
            $assigneeRole
        );
        $ctx->setStepOutput($stepKey, ['task_uuid' => $taskUuid]);

        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_WAITING,
            'resume_at' => $resumeAt,
        ]);

        $execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING);
        $execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_APPROVAL);
        $execution->setCurrentStep($stepKey);
        $execution->setWaitingEvent(null);
        $this->runState->save($execution, $ctx);
    }

    /**
     * @param array<string, mixed> $config
     * @return string UTC 'Y-m-d H:i:s' resume time, ceiling-clamped
     */
    private function computeResumeAt(WorkflowExecutionInterface $execution, string $stepKey, array $config): string
    {
        $maxDays = (int) $this->scopeConfig->getValue(self::CONFIG_MAX_DELAY_DAYS);
        if ($maxDays <= 0) {
            $maxDays = self::DEFAULT_MAX_DELAY_DAYS;
        }
        $timezone = (string) $this->scopeConfig->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORE,
            (int) $execution->getStoreId()
        );

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            [$resume, $clamped] = $this->delayCalculator->computeResumeAt($now, $config, $timezone, $maxDays);
        } catch (\InvalidArgumentException $e) {
            $resume = $now;
            $clamped = false;
            $this->logger->error(sprintf(
                'Step "%s" of execution %d has an invalid duration (%s); resuming immediately',
                $stepKey,
                (int) $execution->getExecutionId(),
                $e->getMessage()
            ));
        }
        if ($clamped) {
            $this->logger->warning(sprintf(
                'Step "%s" of execution %d exceeded the max delay ceiling (%d days); clamped',
                $stepKey,
                (int) $execution->getExecutionId(),
                $maxDays
            ));
        }

        return $resume->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $step
     * @return string|null next step key (null edge = graph end)
     */
    private function runBranchStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        ?WorkflowInterface $workflow,
        Definition $definition,
        string $stepKey,
        array $step
    ): ?string {
        $conditionsSerialized = $step['conditions_serialized'] ?? null;
        $revalidate = (bool) ($step['revalidate_entity'] ?? true);
        $entityType = $this->resolveEntityType($workflow, $ctx);

        $checks = [];
        if (is_string($conditionsSerialized) && $conditionsSerialized !== '') {
            $result = $this->conditionEvaluator->evaluateSerialized(
                $conditionsSerialized,
                $entityType,
                $ctx,
                $revalidate
            );
            $checks = $this->getConditionChecks();
        } else {
            $result = true;
        }

        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
            'result' => StepRows::encode(['result' => $result] + ($checks !== [] ? ['checks' => $checks] : [])),
            'finished_at' => StepRows::now(),
        ], $ctx->getIteration(), $ctx->getParentIteration());
        $this->saveProgress($execution, $ctx);

        $edges = $definition->getStepEdges($stepKey);
        return $result ? $edges['on_true'] : $edges['on_false'];
    }

    /**
     * Switch (schema v3): first-match-wins over the case list, `default`
     * fallback, one shared revalidate_entity flag for the whole step. An
     * empty/absent case condition tree always matches (mirrors branch).
     * Identical persistence discipline to runBranchStep: the step row is
     * written before the edge is followed. Repeat per-case hydrations under
     * revalidate_entity=true are cheap — repositories keep per-request
     * identity registries under the HydrationProvider.
     *
     * @param array<string, mixed> $step
     * @return string|null next step key (null edge = graph end)
     */
    private function runSwitchStep(
        WorkflowExecutionInterface $execution,
        ExecutionContext $ctx,
        ?WorkflowInterface $workflow,
        Definition $definition,
        string $stepKey,
        array $step
    ): ?string {
        $revalidate = (bool) ($step['revalidate_entity'] ?? true);
        $entityType = $this->resolveEntityType($workflow, $ctx);

        $matched = null;
        $target = null;
        $checks = [];
        foreach ((array) ($step['cases'] ?? []) as $case) {
            if (!is_array($case)) {
                continue;
            }
            $conditionsSerialized = $case['conditions_serialized'] ?? null;
            $result = !is_string($conditionsSerialized) || $conditionsSerialized === ''
                || $this->conditionEvaluator->evaluateSerialized(
                    $conditionsSerialized,
                    $entityType,
                    $ctx,
                    $revalidate
                );
            if (is_string($conditionsSerialized) && $conditionsSerialized !== '') {
                $checks += array_filter([(string) $case['key'] => $this->getConditionChecks()]);
            }
            if ($result) {
                $matched = (string) $case['key'];
                $target = isset($case['next']) ? (string) $case['next'] : null;
                break;
            }
        }
        if ($matched === null) {
            $target = $definition->getStepEdges($stepKey)['default'];
        }

        $this->stepRows->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
            'result' => StepRows::encode(['matched' => $matched] + ($checks !== [] ? ['checks' => $checks] : [])),
            'finished_at' => StepRows::now(),
        ], $ctx->getIteration(), $ctx->getParentIteration());
        $this->saveProgress($execution, $ctx);

        return $target;
    }

    private function resolveEntityType(?WorkflowInterface $workflow, ExecutionContext $ctx): string
    {
        return $workflow !== null
            ? $workflow->getEntityType()
            : (string) ($ctx->getWorkflow()['entity_type'] ?? '');
    }

    /**
     * Test runs see ***name*** instead of a secret, unless the shop has switched that off
     */
    private function resolverFor(ExecutionContext $ctx): VariableResolver
    {
        return $ctx->isSimulation() && $this->scopeConfig->isSetFlag(self::CONFIG_REDACT_SHADOW_SECRETS)
            ? $this->redactingVariableResolver
            : $this->variableResolver;
    }

    /**
     * What the conditions of the workflow found, for the page of the run
     */
    private function storeConditionChecks(WorkflowExecutionInterface $execution): void
    {
        $checks = $this->getConditionChecks();
        if ($checks !== []) {
            $this->runState->saveChecks($execution, $checks);
        }
    }

    /**
     * Without extra queries for what no longer mattered, and never a reason for the run to fail
     *
     * @return array<int, array<string, mixed>>
     */
    private function getConditionChecks(): array
    {
        try {
            return $this->secretMask->hideIn($this->conditionEvaluator->getChecks(false));
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Could not describe what conditions found: %s', $e->getMessage()));
            return [];
        }
    }

    /**
     * The final values of a step, for the page of the run. Secrets stay names.
     *
     * @param array<string, mixed> $config
     */
    private function storeInput(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        ActionInterface $action,
        array $config,
        ExecutionContext $ctx
    ): void {
        if ($config === []) {
            return;
        }
        try {
            $input = $this->redactingVariableResolver->resolveActionConfig($action, $config, $ctx);
            array_walk_recursive($input, static function (mixed &$value): void {
                if (is_string($value) && mb_strlen($value) > self::MAX_INPUT_LENGTH) {
                    $value = mb_substr($value, 0, self::MAX_INPUT_LENGTH) . '…';
                }
            });
            $this->stepRows->save(
                $execution,
                $stepKey,
                ['input' => StepRows::encode($input)],
                $ctx->getIteration(),
                $ctx->getParentIteration()
            );
        } catch (\Throwable $e) {
            // Only a note for the merchant, the step itself reports what is wrong
            $this->logger->warning(sprintf(
                'Could not store the input of step "%s" of execution %d: %s',
                $stepKey,
                (int) $execution->getExecutionId(),
                $e->getMessage()
            ));
        }
    }

    private function buildContext(WorkflowExecutionInterface $execution, bool $simulation): ExecutionContext
    {
        $raw = $execution->getContext();
        $data = [];
        if ($raw !== null && $raw !== '') {
            try {
                $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            } catch (\JsonException $e) {
                $this->logger->error(sprintf(
                    'Workflow execution %d has corrupt context JSON; starting from an empty bag',
                    (int) $execution->getExecutionId()
                ));
            }
        }
        return new ExecutionContext(
            $execution,
            is_array($data['trigger'] ?? null) ? $data['trigger'] : [],
            is_array($data['steps'] ?? null) ? $data['steps'] : [],
            $this->runDetails->get($execution) + (is_array($data['workflow'] ?? null) ? $data['workflow'] : []),
            $simulation
        );
    }

    private function loadWorkflow(int $workflowId): ?WorkflowInterface
    {
        try {
            return $this->workflowRepository->getById($workflowId);
        } catch (NoSuchEntityException $e) {
            // Workflow deleted mid-flight: the pinned snapshot still executes (non-simulation)
            return null;
        }
    }

}
