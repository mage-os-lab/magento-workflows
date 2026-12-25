<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

/**
 * What the engine needs from the module that shows approvals to people. Without one,
 * a workflow with an approval step can't be saved, and a run that has one fails.
 *
 * The engine opens and closes approvals here. Decisions come from the other module,
 * through ApprovalService::decide().
 *
 * @api
 */
interface ApprovalTaskManagerInterface
{
    /**
     * Ask for a decision. A run that is delivered twice gets the open approval again.
     *
     * @param WorkflowExecutionInterface $execution
     * @param string $stepKey
     * @param string $title the question, with the values of the record
     * @param string $instructions '' when there are none
     * @param string $dueAt until when, UTC 'Y-m-d H:i:s'
     * @param string|null $assigneeRole name of the role that has to decide, null for everybody with the permission
     * @return string the UUID of the approval
     */
    public function createTask(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        string $title,
        string $instructions,
        string $dueAt,
        ?string $assigneeRole
    ): string;

    /**
     * The time is up, the run goes on without a decision
     */
    public function expireTask(int $executionId, string $stepKey): void;

    /**
     * The run ended another way, nobody has to decide any more
     */
    public function orphanTasks(int $executionId): void;
}
