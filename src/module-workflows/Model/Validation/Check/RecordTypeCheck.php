<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\EntityTypeMetadataProviderInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * The trigger, events a step waits for and actions must fit the kind of record
 * the workflow runs on. All of them only pass a number on, so the number of a
 * customer would otherwise be taken for the order with the same number.
 *
 * FanOutAlignmentCheck looks after workflows that run for related records, and
 * NoRecordCheck after those without a record.
 */
class RecordTypeCheck implements CheckInterface
{
    public const CODE_UNKNOWN = 'RECORD_TYPE_UNKNOWN';
    public const CODE_TRIGGER_MISMATCH = 'RECORD_TYPE_TRIGGER_MISMATCH';
    public const CODE_WAIT_MISMATCH = 'RECORD_TYPE_WAIT_MISMATCH';
    public const CODE_ACTION_MISMATCH = 'RECORD_TYPE_ACTION_MISMATCH';

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly ActionPool $actionPool,
        private readonly EntityTypeMetadataProviderInterface $recordTypes
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $entityType = (string) $subject->getEntityType();
        if ($entityType === '') {
            return [];
        }
        $messages = [$this->checkType($entityType, (string) $subject->getTriggerType())];
        $sent = $this->getSentType((string) $subject->getTriggerRef());
        if ($subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT
            && $entityType !== WorkflowInterface::ENTITY_TYPE_NONE
            && trim((string) $subject->getFanOut()) === ''
            && $sent !== null && $sent !== $entityType
        ) {
            $messages[] = ValidationMessage::error(
                self::CODE_TRIGGER_MISMATCH,
                (string) __(
                    'The trigger and the record type don\'t fit together: the trigger is about "%1", the workflow about'
                    . ' "%2". Choose another trigger or record type.',
                    $this->getLabel($sent),
                    $this->getLabel($entityType)
                )
            );
        }

        $definition = $subject->getDefinition();
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $type = $step['type'] ?? null;
            if ($type === Definition::STEP_WAIT && $entityType !== WorkflowInterface::ENTITY_TYPE_NONE) {
                $sent = $this->getSentType((string) ($step['config']['event'] ?? ''));
                if ($sent !== null && $sent !== $entityType) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_WAIT_MISMATCH,
                        (string) __(
                            'This step waits for an event about "%1", but the workflow is about "%2".'
                            . ' Choose another event.',
                            $this->getLabel($sent),
                            $this->getLabel($entityType)
                        ),
                        $stepKey
                    );
                }
            }
            // Inside a loop the action works on the item, see LoopItems::getRecordId()
            if ($type === Definition::STEP_ACTION && $definition->getLoopOf($stepKey) === null) {
                $messages[] = $this->checkAction((string) ($step['action'] ?? ''), $entityType, $stepKey);
            }
        }
        return array_values(array_filter($messages));
    }

    /**
     * An event of another extension may bring a record only that extension knows
     */
    private function checkType(string $entityType, string $triggerType): ?ValidationMessage
    {
        $types = [];
        foreach ($this->recordTypes->getEntityTypes() as $type) {
            $types[$type->getCode()] = sprintf('%s (%s)', $type->getCode(), $type->getLabel());
        }
        return isset($types[$entityType]) || $triggerType === WorkflowInterface::TRIGGER_TYPE_EVENT
            ? null
            : ValidationMessage::error(
                self::CODE_UNKNOWN,
                (string) __(
                    'A workflow can\'t run on records of the type "%1". Choose one of these: %2.',
                    $entityType,
                    implode(', ', $types)
                )
            );
    }

    private function checkAction(string $code, string $entityType, string $stepKey): ?ValidationMessage
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        if (!$action instanceof ActionMetadataInterface) {
            return null;
        }
        $fits = $action->getApplicableEntities();
        if ($fits === [] || in_array($entityType, $fits, true)) {
            return null;
        }
        return ValidationMessage::error(
            self::CODE_ACTION_MISMATCH,
            (string) __(
                '"%1" doesn\'t work in this workflow: it needs a record of the type "%2", but the workflow is about'
                . ' "%3". Remove the step or choose another one.',
                $action->getLabel(),
                implode(', ', array_map($this->getLabel(...), $fits)),
                $this->getLabel($entityType)
            ),
            $stepKey
        );
    }

    /**
     * What kind of record an event is about, null for an event nobody described
     */
    private function getSentType(string $event): ?string
    {
        return $this->triggerRegistry->getByEvent($event)['entity'] ?? null;
    }

    private function getLabel(string $entityType): string
    {
        if ($entityType === WorkflowInterface::ENTITY_TYPE_NONE) {
            return (string) __('No record');
        }
        return (string) __((string) ($this->triggerRegistry->getEntity($entityType)['label'] ?? $entityType));
    }
}
