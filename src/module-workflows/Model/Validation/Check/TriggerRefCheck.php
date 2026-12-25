<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Finds workflows that would never start.
 *
 *  - Without an event or a schedule: an error.
 *  - With an event nobody has described: a warning. A module can publish events
 *    without an entry in workflow_triggers.xml.
 *  - With an event no installed module delivers, or a schedule without the
 *    scheduler module: a warning, and an error once the workflow is on.
 *
 * The schedule itself is checked by ScheduleCheck of the scheduler module.
 */
class TriggerRefCheck implements CheckInterface
{
    public const CODE_TRIGGER_REF_MISSING = 'TRIGGER_REF_MISSING';
    public const CODE_TRIGGER_REF_UNKNOWN_EVENT = 'TRIGGER_REF_UNKNOWN_EVENT';
    public const CODE_TRIGGER_UNAVAILABLE = 'TRIGGER_UNAVAILABLE';

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly TriggerAvailability $triggerAvailability
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $triggerType = (string) $subject->getTriggerType();
        if ($triggerType !== WorkflowInterface::TRIGGER_TYPE_EVENT
            && $triggerType !== WorkflowInterface::TRIGGER_TYPE_SCHEDULE
        ) {
            return [];
        }

        $triggerRef = trim((string) $subject->getTriggerRef());
        if ($triggerRef === '') {
            $message = $triggerType === WorkflowInterface::TRIGGER_TYPE_EVENT
                ? __('Choose what starts this workflow.')
                : __('Choose when this workflow runs.');

            return [ValidationMessage::error(self::CODE_TRIGGER_REF_MISSING, (string) $message)];
        }

        $isSchedule = $triggerType === WorkflowInterface::TRIGGER_TYPE_SCHEDULE;
        $canStart = $isSchedule
            ? $this->triggerAvailability->runsSchedules()
            : $this->triggerAvailability->isAvailable($triggerRef);
        if (!$canStart) {
            $message = (string) __(
                'The start "%1" doesn\'t work because the extension it needs is switched off or was removed. '
                . 'Switch the extension on again, or choose another start.',
                $isSchedule
                    ? __('On a schedule')
                    : __($this->triggerRegistry->getByEvent($triggerRef)['label'] ?? $triggerRef)
            );
            return [$subject->isEnabled()
                ? ValidationMessage::error(self::CODE_TRIGGER_UNAVAILABLE, $message)
                : ValidationMessage::warning(self::CODE_TRIGGER_UNAVAILABLE, $message)];
        }

        if (!$isSchedule && $this->triggerRegistry->getByEvent($triggerRef) === null) {
            return [ValidationMessage::warning(
                self::CODE_TRIGGER_REF_UNKNOWN_EVENT,
                (string) __(
                    'The start "%1" isn\'t known in this shop, so nobody can tell whether it ever happens. '
                    . 'Ask the developer of the extension, or choose another start.',
                    $triggerRef
                )
            )];
        }

        return [];
    }
}
