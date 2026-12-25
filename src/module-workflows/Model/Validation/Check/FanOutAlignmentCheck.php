<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Checks a workflow that runs for related records ("fan_out"). The relation has to
 * start at the record of the trigger and lead to the record of the workflow. Schedules
 * can't have one: they start one run per record already.
 *
 * A relation that doesn't exist is an error, such a workflow would never run.
 */
class FanOutAlignmentCheck implements CheckInterface
{
    public const CODE_MALFORMED = 'FAN_OUT_MALFORMED';
    public const CODE_AGGREGATED_UNSUPPORTED = 'FAN_OUT_AGGREGATED_UNSUPPORTED';
    public const CODE_SCHEDULE_UNSUPPORTED = 'FAN_OUT_SCHEDULE_UNSUPPORTED';
    public const CODE_UNKNOWN_RELATION = 'FAN_OUT_UNKNOWN_RELATION';
    public const CODE_SOURCE_MISMATCH = 'FAN_OUT_SOURCE_MISMATCH';
    public const CODE_TARGET_MISMATCH = 'FAN_OUT_TARGET_MISMATCH';

    public function __construct(
        private readonly RelationPool $relationPool,
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $fanOut = $subject->getFanOut();
        if ($fanOut === null || trim($fanOut) === '') {
            return [];
        }

        // Fan-out on an aggregated workflow would silently compose "expand
        // per target, then collapse into one digest" — a direction neither
        // feature documents or tests (batch-aggregation reserves only the
        // inverse, digest→fan-out, as future work). Refuse the combination
        // until it is a designed behavior.
        if ($context->getWorkflowKind() === ValidationContext::KIND_AGGREGATED) {
            return [ValidationMessage::error(
                self::CODE_AGGREGATED_UNSUPPORTED,
                (string) __(
                    'A workflow that collects events can\'t also run for related records. Turn one of the two off.'
                )
            )];
        }

        $config = json_decode($fanOut, true);
        $relationCode = is_array($config) ? ($config['relation'] ?? null) : null;
        if (!is_string($relationCode) || $relationCode === '') {
            return [ValidationMessage::error(
                self::CODE_MALFORMED,
                (string) __('The setting for related records can\'t be read. Choose them again.')
            )];
        }

        // A schedule workflow already fans out over its match query; refuse the
        // stacked relation fan-out before judging types.
        if ($subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_SCHEDULE) {
            return [ValidationMessage::error(
                self::CODE_SCHEDULE_UNSUPPORTED,
                (string) __(
                    'A workflow that runs at set times already starts once for each record it finds, so it can\'t run'
                    . ' for related records. Remove them, or choose another trigger.'
                )
            )];
        }

        if (!$this->relationPool->has($relationCode)) {
            return [ValidationMessage::error(
                self::CODE_UNKNOWN_RELATION,
                (string) __(
                    'The related records "%1" are not available in this shop. Choose others, or install the extension'
                    . ' they belong to.',
                    $relationCode
                )
            )];
        }

        $relation = $this->relationPool->get($relationCode);
        $messages = [];

        $triggerEntity = $this->triggerSourceEntity($subject);
        if ($triggerEntity !== null && $triggerEntity !== $relation->getSourceEntityType()) {
            $messages[] = ValidationMessage::error(
                self::CODE_SOURCE_MISMATCH,
                (string) __(
                    'The related records don\'t fit the trigger: it is about "%1", but "%2" needs "%3". Choose other'
                    . ' related records or another trigger.',
                    $this->getLabel($triggerEntity),
                    __($relation->getLabel()),
                    $this->getLabel($relation->getSourceEntityType())
                )
            );
        }

        $entityType = (string) $subject->getEntityType();
        if ($entityType !== '' && $entityType !== $relation->getTargetEntityType()) {
            $messages[] = ValidationMessage::error(
                self::CODE_TARGET_MISMATCH,
                (string) __(
                    'The related records don\'t fit the workflow: "%1" gives "%2", but the workflow is about "%3".'
                    . ' Choose other related records or another record type.',
                    __($relation->getLabel()),
                    $this->getLabel($relation->getTargetEntityType()),
                    $this->getLabel($entityType)
                )
            );
        }

        return $messages;
    }

    private function getLabel(string $entityType): string
    {
        return (string) __((string) ($this->triggerRegistry->getEntity($entityType)['label'] ?? $entityType));
    }

    /**
     * The source entity type the trigger fires on: for an event trigger it is
     * the declared entity of the async event; null when it cannot be determined
     * (unregistered event, or a non-event trigger), in which case the source
     * alignment is not judged here.
     */
    private function triggerSourceEntity(ValidationSubject $subject): ?string
    {
        if ($subject->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT) {
            return null;
        }
        $triggerRef = (string) $subject->getTriggerRef();
        if ($triggerRef === '') {
            return null;
        }
        $trigger = $this->triggerRegistry->getByEvent($triggerRef);
        $entity = $trigger['entity'] ?? null;

        return is_string($entity) && $entity !== '' ? $entity : null;
    }
}
