<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Exception\ApprovalDecisionException;
use MageOS\WorkflowsApprovals\Model\Exception\MassDecideCapExceededException;
use Psr\Log\LoggerInterface;

/**
 * Decides the selected approvals one after the other, like somebody who opens each of
 * them. Those that can't be decided together with others are left out and counted.
 */
class MassDecideProcessor
{
    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly BulkDecideFilter $bulkDecideFilter,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param ApprovalInterface[] $tasks the selected rows (any status; ineligible ones are counted, not decided)
     * @param string $decision 'approved' | 'rejected'
     * @throws MassDecideCapExceededException before any row is touched when $tasks exceeds $cap
     */
    public function process(
        array $tasks,
        string $decision,
        ?string $note,
        string $actorType,
        string $actorId,
        int $cap,
        ?string $internalNote = null
    ): MassDecideResult {
        if (count($tasks) > $cap) {
            throw new MassDecideCapExceededException(count($tasks), $cap);
        }

        $result = new MassDecideResult();
        foreach ($tasks as $task) {
            $this->processOne($task, $decision, $note, $internalNote, $actorType, $actorId, $result);
        }
        return $result;
    }

    private function processOne(
        ApprovalInterface $task,
        string $decision,
        ?string $note,
        ?string $internalNote,
        string $actorType,
        string $actorId,
        MassDecideResult $result
    ): void {
        if (!$this->bulkDecideFilter->isEligible($task, $decision)) {
            if ($task->getStatus() !== ApprovalInterface::STATUS_OPEN) {
                $result->addAlreadyDecided();
            } else {
                $result->addSkippedNotBulk();
            }
            return;
        }

        try {
            $this->approvalService->decide(
                $task->getUuid(),
                $decision,
                $note,
                [],
                $actorType,
                $actorId,
                $internalNote
            );
            $result->addDecided();
        } catch (ApprovalDecisionException $e) {
            match ($e->getApprovalCode()) {
                ApprovalDecisionException::CODE_ALREADY_DECIDED,
                ApprovalDecisionException::CODE_EXECUTION_GONE => $result->addAlreadyDecided(),
                ApprovalDecisionException::CODE_ROLE_REQUIRED => $result->addForSomebodyElse(),
                ApprovalDecisionException::CODE_NOTE_REQUIRED => $result->addWithoutNote(),
                default => $this->addFailure($task, $e, $result),
            };
        } catch (\Throwable $e) {
            $this->addFailure($task, $e, $result);
        }
    }

    private function addFailure(ApprovalInterface $task, \Throwable $e, MassDecideResult $result): void
    {
        $result->addFailed();
        $this->logger->error(sprintf(
            'Mass-decide failed for task %s: %s',
            $task->getUuid(),
            $e->getMessage()
        ), ['exception' => $e]);
    }
}
