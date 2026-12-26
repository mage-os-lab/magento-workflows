<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Stub;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsApprovals\Model\Notification\ParkNotifier;

class RecordingParkNotifier extends ParkNotifier
{
    /** @var string[] uuids of the approvals people heard about */
    public array $told = [];

    public function __construct()
    {
    }

    public function notify(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        string $uuid,
        string $question,
        string $instructions,
        string $dueAt,
        ?int $userId = null,
        bool $isReminder = false
    ): void {
        $this->told[] = $uuid;
    }
}
