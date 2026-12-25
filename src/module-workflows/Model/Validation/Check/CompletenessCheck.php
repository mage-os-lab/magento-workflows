<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ConfigForm;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Names what is still missing before a workflow can run, step by step.
 *
 * Reads the raw definition: an unfinished one often can't be parsed, and then
 * the merchant needs to know which field to fill in.
 */
class CompletenessCheck implements CheckInterface
{
    public const CODE_STEPS_MISSING = 'STEPS_MISSING';
    public const CODE_ENTITY_TYPE_MISSING = 'ENTITY_TYPE_MISSING';
    public const CODE_ENTRY_MISSING = 'ENTRY_MISSING';
    public const CODE_STEP_INCOMPLETE = 'STEP_INCOMPLETE';
    public const CODE_CONDITION_EMPTY = 'CONDITION_EMPTY';

    public function __construct(
        private readonly ActionPool $actionPool
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if (!$subject->isEnabled()) {
            return [];
        }
        $definition = json_decode($subject->getDefinitionJson(), true);
        if (!is_array($definition)) {
            return [];
        }
        $messages = [];
        if ((string) $subject->getEntityType() === ''
            && (trim((string) $subject->getTriggerRef()) !== ''
                || $subject->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_MANUAL)
        ) {
            $messages[] = ValidationMessage::error(
                self::CODE_ENTITY_TYPE_MISSING,
                (string) __('Choose what this workflow works with, such as orders or customers.')
            );
        }
        $steps = array_filter((array) ($definition['steps'] ?? []), 'is_array');
        if ($steps === []) {
            $messages[] = ValidationMessage::error(
                self::CODE_STEPS_MISSING,
                (string) __('Add at least one step. Without steps, this workflow does nothing.')
            );
            return $messages;
        }
        if (($definition['entry'] ?? null) === null) {
            $messages[] = ValidationMessage::error(
                self::CODE_ENTRY_MISSING,
                (string) __('Connect the start to the first step.')
            );
        }
        foreach ($steps as $stepKey => $step) {
            array_push($messages, ...$this->checkStep((string) $stepKey, $step));
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $step
     * @return ValidationMessageInterface[]
     */
    private function checkStep(string $stepKey, array $step): array
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $missing = match ($step['type'] ?? null) {
            Definition::STEP_ACTION => $this->missingInAction($step, $config),
            Definition::STEP_DELAY => array_filter([
                'duration' => empty($config['duration']) ? __('Choose how long to wait.') : null,
            ]),
            Definition::STEP_WAIT => array_filter([
                'event' => empty($config['event']) ? __('Choose what to wait for.') : null,
                'timeout' => empty($config['timeout']) ? __('Choose how long to wait at most.') : null,
            ]),
            Definition::STEP_APPROVAL => array_filter([
                'title' => empty($config['title']) ? __('Say what needs to be approved.') : null,
                'timeout' => empty($config['timeout']) ? __('Choose how long to wait for a decision.') : null,
            ]),
            Definition::STEP_SWITCH => array_filter([
                'cases' => empty($step['cases']) ? __('Add at least one path.') : null,
            ]),
            default => [],
        };
        $messages = array_map(
            static fn ($text, int|string $field): ValidationMessage => ValidationMessage::error(
                self::CODE_STEP_INCOMPLETE,
                (string) $text,
                $stepKey,
                field: is_string($field) ? $field : null
            ),
            array_values($missing),
            array_keys($missing)
        );
        if (($step['type'] ?? null) === Definition::STEP_BRANCH
            && !$this->hasConditions($step['conditions_serialized'] ?? null)
        ) {
            $messages[] = ValidationMessage::warning(
                self::CODE_CONDITION_EMPTY,
                (string) __('This check has no condition, so it always goes on with "Yes".'),
                $stepKey
            );
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $config
     * @return array<int|string, \Magento\Framework\Phrase> by field
     */
    private function missingInAction(array $step, array $config): array
    {
        $code = $step['action'] ?? '';
        if (!is_string($code) || $code === '') {
            return [__('Choose what this step does.')];
        }
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        if (!$action instanceof ActionMetadataInterface) {
            return [];
        }
        $form = $action->getConfigForm();
        // The editor shows a default, but only stores what people change
        $config += array_column($form, 'default', 'name');
        $missing = [];
        foreach ($form as $field) {
            $value = $config[$field['name'] ?? ''] ?? null;
            $isEmpty = ($field['type'] ?? '') === 'boolean'
                // A required switch is a confirmation: it must be on
                ? !filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : $value === null || $value === [] || (is_string($value) && trim($value) === '');
            if (!empty($field['required']) && $isEmpty && ConfigForm::isShown($field, $config)) {
                $missing[(string) $field['name']] = __('"%1" is missing.', __((string) ($field['label'] ?? '')));
            }
        }
        return $missing;
    }

    private function hasConditions(mixed $serialized): bool
    {
        $tree = is_string($serialized) ? json_decode($serialized, true) : null;

        // A single condition doesn't need a group
        return is_array($tree) && (!empty($tree['conditions']) || isset($tree['attribute']));
    }
}
