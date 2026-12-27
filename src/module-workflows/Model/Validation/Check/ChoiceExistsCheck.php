<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ConfigForm;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * A step names a discount, a category or a customer group that this shop doesn't
 * have: the workflow comes from another shop, or somebody deleted it since.
 */
class ChoiceExistsCheck implements CheckInterface
{
    public const CODE_CHOICE_MISSING = 'CHOICE_MISSING';

    /** @var array<string, array<string, true>> values of each list during one check, a shop can have many categories */
    private array $values = [];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly OptionSourcePool $optionSourcePool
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
        $this->values = [];
        $messages = [];
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            $code = (string) ($step['action'] ?? '');
            $action = ($step['type'] ?? null) === Definition::STEP_ACTION && $this->actionPool->has($code)
                ? $this->actionPool->get($code)
                : null;
            if ($action instanceof ActionMetadataInterface) {
                array_push($messages, ...$this->checkStep($action, (array) ($step['config'] ?? []), (string) $stepKey));
            }
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $config
     * @return ValidationMessage[]
     */
    private function checkStep(ActionMetadataInterface $action, array $config, string $stepKey): array
    {
        $form = $action->getConfigForm();
        $all = $config + array_column($form, 'default', 'name');
        $messages = [];
        foreach ($form as $field) {
            $value = $config[$field['name'] ?? ''] ?? null;
            // Accounts of a service are the business of ConnectionCheck
            if (isset($field['connection']) || !ConfigForm::isShown($field, $all)) {
                continue;
            }
            $isList = in_array($field['type'] ?? '', ['multiselect', 'tags'], true);
            foreach ($isList && is_string($value) ? explode(',', $value) : (array) $value as $single) {
                $single = is_scalar($single) ? trim((string) $single) : '';
                if ($single === '' || str_contains($single, '{{') || $this->exists($single, $field)) {
                    continue;
                }
                $text = (string) __(
                    '"%1": what was chosen (%2) doesn\'t exist in this shop. Choose something else.',
                    $field['label'] ?? $field['name'],
                    $single
                );
                // A record without its number can't be found. A code might still work, even if no list offers it.
                $messages[] = ctype_digit($single)
                    ? ValidationMessage::error(self::CODE_CHOICE_MISSING, $text, $stepKey, field: $field['name'])
                    : ValidationMessage::warning(self::CODE_CHOICE_MISSING, $text, $stepKey, field: $field['name']);
            }
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function exists(string $value, array $field): bool
    {
        $source = $field['options_search']['source'] ?? null;
        if (is_string($source)) {
            if (!$this->optionSourcePool->has($source)) {
                return true;
            }
            $options = $this->optionSourcePool->get($source);
            $this->values[$source] ??= array_fill_keys(array_column($options->all(), 'value'), true);

            return isset($this->values[$source][$value]) || $options->hasValue($value);
        }
        $codes = array_column((array) ($field['options'] ?? []), 'value');

        // Some steps read their codes in capital and small letters
        return $codes === []
            || array_filter($codes, 'is_array') !== []
            || in_array(strtolower($value), array_map(strtolower(...), array_map(strval(...), $codes)), true);
    }
}
