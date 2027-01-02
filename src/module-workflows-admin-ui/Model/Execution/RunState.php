<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Execution\RunSummary;

/**
 * The status of a run as people see it. "Waiting" is fine, unless the run waits for them
 * or for the next attempt after an error.
 */
class RunState
{
    public const RETRYING = 'retrying';
    public const DECISION = 'decision';

    /** A run that is over, but nothing happened, or only a part of it */
    public const NOTHING = 'nothing';
    public const PARTLY = 'partly';

    /** What went wrong */
    public const PROBLEMS = [WorkflowExecutionInterface::STATUS_FAILED, self::RETRYING];

    /** Not over yet */
    public const OPEN = [...RunControl::OPEN_STATUSES, self::RETRYING, self::DECISION];

    /** State => what the run waits for */
    public const WAITING_FOR = [
        self::RETRYING => WorkflowExecutionInterface::WAITING_FOR_RETRY,
        self::DECISION => WorkflowExecutionInterface::WAITING_FOR_APPROVAL,
    ];

    /**
     * @param string|null $level what came out of the run, see RunSummary
     */
    public static function of(string $status, ?string $waitingFor, ?string $level = null): string
    {
        return match ($status) {
            WorkflowExecutionInterface::STATUS_WAITING
                => array_search($waitingFor, self::WAITING_FOR, true) ?: $status,
            WorkflowExecutionInterface::STATUS_COMPLETE => match ($level) {
                RunSummary::NOTHING => self::NOTHING,
                RunSummary::PROBLEM => self::PARTLY,
                default => $status,
            },
            default => $status,
        };
    }
}
