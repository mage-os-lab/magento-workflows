<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * What a workflow without a record can't do: start with an event that brings a
 * record, or wait for an event of "its" record.
 */
class NoRecordCheck implements CheckInterface
{
    public const CODE_NO_RECORD_EVENT = 'NO_RECORD_EVENT';
    public const CODE_NO_RECORD_WAIT = 'NO_RECORD_WAIT';

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if ($subject->getEntityType() !== WorkflowInterface::ENTITY_TYPE_NONE) {
            return [];
        }
        $messages = [];
        // Some events have no record themselves, for example a deleted customer
        $trigger = $this->triggerRegistry->getByEvent((string) $subject->getTriggerRef());
        if ($subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT
            && ($trigger['entity'] ?? null) !== WorkflowInterface::ENTITY_TYPE_NONE
        ) {
            $messages[] = ValidationMessage::error(
                self::CODE_NO_RECORD_EVENT,
                (string) __('This start brings a record. Choose the record type the workflow runs on.')
            );
        }
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            if (($step['type'] ?? null) === Definition::STEP_WAIT) {
                $messages[] = ValidationMessage::error(
                    self::CODE_NO_RECORD_WAIT,
                    (string) __('This workflow runs without a record, so there is no event this step can wait for.'),
                    (string) $stepKey
                );
            }
        }
        return $messages;
    }
}
