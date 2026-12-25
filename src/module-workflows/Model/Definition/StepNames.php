<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ConfigForm;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * What the editor calls the steps, their paths and their settings.
 */
class StepNames
{
    /**
     * @var array<string, array<int, array<string, mixed>>> action code => fields, a list of workflows asks often
     */
    private array $forms = [];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * The name a merchant gave the step, or else what it does
     */
    public function getNameIn(Definition $definition, string $stepKey): string
    {
        return $this->getName(
            $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [],
            $definition->getStepTitle($stepKey)
        );
    }

    /**
     * @param array<string, mixed> $step
     * @param string $ownName given by a merchant
     */
    public function getName(array $step, string $ownName = ''): string
    {
        if (trim($ownName) !== '') {
            return trim($ownName);
        }
        return (string) match ($step['type'] ?? null) {
            Definition::STEP_ACTION => $this->getActionName($step),
            Definition::STEP_DELAY => $this->getDelayName($step),
            Definition::STEP_WAIT => $this->getWaitName((string) ($step['config']['event'] ?? '')),
            Definition::STEP_APPROVAL => __('Ask for approval'),
            Definition::STEP_BRANCH => __('Check a condition'),
            Definition::STEP_SWITCH => __('Split into several paths'),
            Definition::STEP_STOP => __('Stop here'),
            Definition::STEP_FOREACH => __('Repeat for each item'),
            default => __('Unknown step'),
        };
    }

    /**
     * "Disable Product" for the action "Enable or Disable Product" that disables,
     * "Set Stock to 7" for one with that quantity: see "step_title" of the fields.
     *
     * @param string $label of the action
     * @param array<int, array<string, mixed>> $form fields of the action
     * @param array<string, mixed> $config settings of the step
     */
    public static function getNameOfAction(string $label, array $form, array $config): string
    {
        $all = $config + array_column($form, 'default', 'name');
        foreach ($form as $field) {
            $value = $all[$field['name'] ?? ''] ?? null;
            if (!is_scalar($value) || !ConfigForm::isShown($field, $all)) {
                continue;
            }
            $value = trim((string) $value);
            $titles = array_column($field['options'] ?? [], 'step_title', 'value');
            $title = (string) ($titles[$value] ?? $field['step_title'] ?? '');
            $isSet = ($field['type'] ?? '') === 'boolean'
                ? !in_array($value, ['', '0', 'false'], true)
                : $value !== '' && !str_contains($value, '{{');
            if ($title !== '' && $isSet) {
                return str_replace('%1', self::getChoice($field, $value), $title);
            }
        }
        return $label;
    }

    /**
     * @param array<string, mixed> $step
     */
    private function getDelayName(array $step): string
    {
        $duration = $step['config']['duration'] ?? null;

        return is_string($duration) && $duration !== ''
            ? (string) __('Wait %1', Duration::toText($duration))
            : (string) __('Wait');
    }

    private function getWaitName(string $event): string
    {
        $trigger = $this->triggerRegistry->getByEvent($event);

        return $trigger === null
            ? (string) __('Wait until something happens')
            : __('Wait for:') . ' ' . __($trigger['label']);
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function getChoice(array $field, string $value): string
    {
        return (string) (array_column($field['options'] ?? [], 'label', 'value')[$value] ?? $value);
    }

    /**
     * Paths are stored by a key without spaces, "5_stars" for "5 stars".
     * "case_2" is what older versions named them.
     *
     * @param array<string, mixed> $step a switch
     */
    public static function getPathName(array $step, string $pathKey): string
    {
        foreach ((array) ($step['cases'] ?? []) as $case) {
            $label = is_array($case) && ($case['key'] ?? null) === $pathKey ? $case['label'] ?? null : null;
            if (is_string($label) && trim($label) !== '') {
                return trim($label);
            }
        }
        return preg_match('/^(?:case|path)_(\d+)$/', $pathKey, $matches)
            ? (string) __('Path %1', $matches[1])
            : str_replace('_', ' ', $pathKey);
    }

    /**
     * @param array<string, mixed> $step
     */
    public function getFieldName(array $step, string $field): string
    {
        $type = $step['type'] ?? null;
        if ($type === Definition::STEP_ACTION) {
            $action = $this->getAction($step);
            foreach ($action === null ? [] : $this->getForm($action) as $meta) {
                if (($meta['name'] ?? null) === $field) {
                    return (string) __((string) ($meta['label'] ?? $field));
                }
            }
            return ucfirst(str_replace('_', ' ', $field));
        }
        return (string) match ([$type, $field]) {
            [Definition::STEP_DELAY, 'duration'] => __('How long'),
            [Definition::STEP_DELAY, 'business_days'] => __('Count working days only'),
            [Definition::STEP_DELAY, 'at'] => __('Then continue at'),
            [Definition::STEP_DELAY, 'full_days'] => __('Count full days first'),
            [Definition::STEP_WAIT, 'event'] => __('Wait until'),
            [Definition::STEP_WAIT, 'timeout'] => __('For at most'),
            [Definition::STEP_APPROVAL, 'title'] => __('Question'),
            [Definition::STEP_APPROVAL, 'instructions'] => __('Background for the person who decides'),
            [Definition::STEP_APPROVAL, 'timeout'] => __('Wait for a decision for at most'),
            [Definition::STEP_APPROVAL, 'notify_emails'] => __('Tell these people by email'),
            [Definition::STEP_APPROVAL, 'payload_fields'] => __('Ask for more details'),
            [Definition::STEP_APPROVAL, 'assignee_role'],
            [Definition::STEP_APPROVAL, 'assignee_user'] => __('Who decides'),
            [Definition::STEP_APPROVAL, 'remind_every'] => __('Ask again every'),
            [Definition::STEP_APPROVAL, 'reject_needs_note'] => __('A rejection needs a note'),
            [Definition::STEP_APPROVAL, 'allow_bulk'] => __('Can be decided together with others'),
            [Definition::STEP_FOREACH, 'list'] => __('Go through'),
            default => ucfirst(str_replace('_', ' ', $field)),
        };
    }

    /**
     * @param array<string, mixed> $step
     */
    private function getActionName(array $step): string
    {
        $action = $this->getAction($step);
        if ($action !== null) {
            return self::getNameOfAction(
                $action->getLabel(),
                $this->getForm($action),
                (array) ($step['config'] ?? [])
            );
        }
        return is_string($step['action'] ?? null) ? $step['action'] : (string) __('Unknown step');
    }

    /**
     * @param array<string, mixed> $step
     */
    private function getAction(array $step): ?ActionMetadataInterface
    {
        $code = $step['action'] ?? null;
        $action = is_string($code) && $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

        return $action instanceof ActionMetadataInterface ? $action : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getForm(ActionMetadataInterface $action): array
    {
        return $this->forms[$action->getCode()] ??= $action->getConfigForm();
    }
}
