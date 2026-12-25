<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model\Validation;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsScheduler\Model\Schedule;
use MageOS\WorkflowsScheduler\Model\ScheduleStore;

/**
 * A schedule must be complete, and an enabled workflow needs at least one run ahead.
 */
class ScheduleCheck implements CheckInterface
{
    public const CODE_SCHEDULE_INVALID = 'SCHEDULE_INVALID';
    public const CODE_SCHEDULE_OVER = 'SCHEDULE_OVER';

    public function __construct(
        private readonly ScheduleStore $scheduleStore
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $triggerRef = trim((string) $subject->getTriggerRef());
        if ($subject->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_SCHEDULE || $triggerRef === '') {
            return []; // a missing schedule is TriggerRefCheck's error
        }

        try {
            $next = Schedule::fromTriggerRef($triggerRef)
                ->getNext(new \DateTimeImmutable(), $this->scheduleStore->getTimezone([]));
        } catch (\InvalidArgumentException $e) {
            return [ValidationMessage::error(self::CODE_SCHEDULE_INVALID, $e->getMessage())];
        }
        if ($next !== null) {
            return [];
        }
        $message = (string) __('This schedule has no run in the future. Choose a later date.');

        return [$subject->isEnabled()
            ? ValidationMessage::error(self::CODE_SCHEDULE_OVER, $message)
            : ValidationMessage::warning(self::CODE_SCHEDULE_OVER, $message)];
    }
}
