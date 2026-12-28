<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\PublishedDelay;
use Psr\Log\LoggerInterface;

/**
 * Continues a run after a delay, a wait or an approval. The conditions of the workflow aren't
 * checked again.
 *
 * - After a delay, current_step is the next step already.
 * - After a wait, the result of the step has the event, or nothing if the time was up.
 * - After an approval, it has the decision, or nothing if the time was up.
 *
 * What was decided or happened becomes the result of the step and says which way the run takes.
 */
class ResumeConsumer
{
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly Executor $executor,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly RetryLater $retryLater,
        private readonly RunLock $runLock,
        private readonly ?ApprovalTaskManagerInterface $approvalTaskManager = null,
        private readonly ?PublishedDelay $publishedDelay = null
    ) {
    }

    /**
     * A failure that may go away is tried again later, see RetryLater
     */
    public function process(string $executionId): void
    {
        $this->runLock->with((int) $executionId, fn () => $this->resume((int) $executionId));
    }

    private function resume(int $id): void
    {
        $this->entityCacheCleaner->clean();
        try {
            $execution = $this->executionRepository->getById($id);
        } catch (NoSuchEntityException $e) {
            $this->logger->warning(sprintf('Workflow resume: execution %d not found; message dropped', $id));
            return;
        }

        // Whoever ends a waiting step makes the run pending first. A run that is still
        // waiting has reached its next waiting step, and this is a second copy of the message.
        if (!in_array($execution->getStatus(), [
            WorkflowExecutionInterface::STATUS_PENDING,
            WorkflowExecutionInterface::STATUS_RUNNING,
        ], true)) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $stepTable = $this->resourceConnection->getTableName(self::STEP_TABLE);

        // Snapshot the parked step before closing it: wait routing needs its
        // key and the resolution the resume path recorded.
        $parked = $connection->fetchRow(
            $connection->select()
                ->from($stepTable, ['step_key', 'result', 'error'])
                ->where('execution_id = ?', $id)
                ->where('status = ?', WorkflowExecutionStepInterface::STATUS_WAITING)
                ->limit(1)
        );

        // With an error, the step only waited to run again (RetryLater) and is still to do
        $runsAgain = is_array($parked) && ($parked['error'] ?? null) !== null;
        $key = is_array($parked) && !$runsAgain ? (string) $parked['step_key'] : '';
        $definition = $key !== '' ? $this->parkedDefinition($execution, $key) : null;
        $step = $definition?->getStep($key);
        $follow = ($step['type'] ?? '') === Definition::STEP_DELAY && !empty($step['config']['follow_changes']);
        // All or nothing, or a crash in between would forget how the wait ended.
        $connection->beginTransaction();
        try {
            $update = $runsAgain ? ['status' => WorkflowExecutionStepInterface::STATUS_PENDING] : [
                'status' => WorkflowExecutionStepInterface::STATUS_COMPLETE,
                'finished_at' => gmdate('Y-m-d H:i:s'),
            ];
            if ($follow) {
                if ($this->publishedDelay === null) {
                    throw new \LogicException('The published delay handler is missing.');
                }
                $version = $execution->getWorkflowVersion();
                if (!$this->publishedDelay->prepare($execution, $definition, $key)) {
                    $connection->commit();
                    return;
                }
                if ($execution->getWorkflowVersion() !== $version) {
                    $update['result'] = json_encode([
                        'from_version' => $version, 'to_version' => $execution->getWorkflowVersion(),
                    ], JSON_THROW_ON_ERROR);
                }
            }

            // Close out the delay/wait step that parked this execution.
            $connection->update(
                $stepTable,
                $update,
                [
                    'execution_id = ?' => $id,
                    'status = ?' => WorkflowExecutionStepInterface::STATUS_WAITING,
                ]
            );

            if ($definition !== null) {
                $this->routeParkedStep($execution, $definition, $key, $parked['result'] ?? null);
            }

            $execution->setStatus(WorkflowExecutionInterface::STATUS_RUNNING);
            $this->executionRepository->save($execution);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        try {
            $this->executor->execute($id);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Workflow resume of execution %d hit a retryable failure: %s', $id, $e->getMessage()),
                ['exception' => $e]
            );
            $this->retryLater->handle($id, $e);
        }
    }

    private function parkedDefinition(WorkflowExecutionInterface $execution, string $stepKey): ?Definition
    {
        try {
            $definition = Definition::fromJson($execution->getDefinitionSnapshot());
        } catch (\InvalidArgumentException $e) {
            // Corrupt snapshot: let the executor fail the execution uniformly
            $this->logger->error(sprintf(
                'Resume routing of execution %d found an invalid definition snapshot: %s',
                (int) $execution->getExecutionId(),
                $e->getMessage()
            ));
            return null;
        }
        return $definition->hasStep($stepKey) ? $definition : null;
    }

    /**
     * An event or approval routes on its original edges. A delay has already
     * chosen its next step, either at parking or during publication checks.
     */
    private function routeParkedStep(
        WorkflowExecutionInterface $execution,
        Definition $definition,
        string $stepKey,
        ?string $resultJson
    ): void {
        switch ($definition->getStep($stepKey)['type'] ?? null) {
            case Definition::STEP_WAIT:
                $this->routeWaitStep($execution, $definition, $stepKey, $resultJson);
                break;
            case Definition::STEP_APPROVAL:
                $this->routeApprovalStep($execution, $definition, $stepKey, $resultJson);
                break;
            // delay: current_step already points AFTER the delay, no routing.
        }
    }

    /**
     * Route a resumed wait step: pick on_event / on_timeout from the pinned
     * definition and surface {resolution, event} as the step's output so
     * later steps can interpolate {{ steps.<key>.event.* }}.
     */
    private function routeWaitStep(
        WorkflowExecutionInterface $execution,
        Definition $definition,
        string $stepKey,
        ?string $resultJson
    ): void {
        $resolution = 'timeout';
        $eventPayload = null;
        if (is_string($resultJson) && $resultJson !== '') {
            $decoded = json_decode($resultJson, true);
            if (is_array($decoded) && ($decoded['resolution'] ?? null) === 'event') {
                $resolution = 'event';
                $eventPayload = is_array($decoded['event'] ?? null) ? $decoded['event'] : null;
            }
        }

        $edges = $definition->getStepEdges($stepKey);
        $edge = $resolution === 'event' ? $edges['on_event'] : $edges['on_timeout'];

        $this->injectStepOutput($execution, $stepKey, array_filter([
            'resolution' => $resolution,
            'event' => $eventPayload,
        ], static fn ($v) => $v !== null));

        $execution->setCurrentStep($edge !== null ? (string) $edge : null);
        $execution->setWaitingEvent(null);
    }

    /**
     * Route a resumed approval gate (schema v4): approved → on_approved,
     * rejected → on_rejected, anything else/absent → on_timeout. The addon's
     * ApprovalService writes {resolution, note, payload, decided_by} into the
     * step result before publishing a decision; the timeout sweeper leaves no
     * result. Approved/rejected surface that full shape (nulls filtered) as the
     * step output; a timeout surfaces only {resolution:'timeout'} and expires
     * the open task through the seam (skipped silently when the addon is
     * uninstalled — parked gates still resume by timeout, but tasks orphan).
     */
    private function routeApprovalStep(
        WorkflowExecutionInterface $execution,
        Definition $definition,
        string $stepKey,
        ?string $resultJson
    ): void {
        $decoded = [];
        if (is_string($resultJson) && $resultJson !== '') {
            $maybe = json_decode($resultJson, true);
            if (is_array($maybe)) {
                $decoded = $maybe;
            }
        }
        $resolution = $decoded['resolution'] ?? null;
        $edges = $definition->getStepEdges($stepKey);

        if ($resolution === 'approved' || $resolution === 'rejected') {
            $edge = $resolution === 'approved' ? $edges['on_approved'] : $edges['on_rejected'];
            $output = array_filter([
                'resolution' => $resolution,
                'note' => $decoded['note'] ?? null,
                'payload' => is_array($decoded['payload'] ?? null) ? $decoded['payload'] : null,
                'decided_by' => $decoded['decided_by'] ?? null,
            ], static fn ($v) => $v !== null);
        } else {
            $edge = $edges['on_timeout'];
            $output = ['resolution' => 'timeout'];
            if ($this->approvalTaskManager !== null) {
                // Best-effort expiry marking: the parked step row was already
                // closed above, so an escaping exception here would redeliver
                // into a routing loop (no waiting row found, routing skipped,
                // current_step still the gate, the executor re-parks it). Log
                // and keep routing on_timeout; the addon's reconciliation
                // sweep is the backstop for a task left open.
                try {
                    $this->approvalTaskManager->expireTask((int) $execution->getExecutionId(), $stepKey);
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        'Expiring the approval task for execution %d step "%s" failed: %s',
                        (int) $execution->getExecutionId(),
                        $stepKey,
                        $e->getMessage()
                    ));
                }
            }
        }

        $this->injectStepOutput($execution, $stepKey, $output);
        $execution->setCurrentStep($edge !== null ? (string) $edge : null);
        $execution->setWaitingEvent(null);
    }

    /**
     * @param array<string, mixed> $output
     */
    private function injectStepOutput(WorkflowExecutionInterface $execution, string $stepKey, array $output): void
    {
        $raw = $execution->getContext();
        $data = [];
        if ($raw !== null && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        if (!is_array($data['steps'] ?? null)) {
            $data['steps'] = [];
        }
        $data['steps'][$stepKey] = $output;
        // Preserve {} (not []) for the empty maps, matching Executor::persistContext
        foreach (['trigger', 'workflow'] as $key) {
            if (($data[$key] ?? null) === []) {
                $data[$key] = new \stdClass();
            }
        }
        $execution->setContext(json_encode($data, JSON_UNESCAPED_SLASHES));
    }
}
