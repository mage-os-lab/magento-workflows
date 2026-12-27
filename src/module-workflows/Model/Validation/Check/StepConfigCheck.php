<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ExtendedRetryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ConfigForm;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Editor\AdminNumbers;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Steps that can only fail, whatever record comes: "emma" as an email address, "1.000,50" as a number, an
 * address the shop never calls, or a product step without a product. Says what the run would say.
 *
 * In a form, "format" => "emails" is a list of addresses. "record" names the kind of record that makes the
 * field unnecessary, and "without_record" is the message when the workflow has none.
 */
class StepConfigCheck implements CheckInterface
{
    public const CODE = 'STEP_CANNOT_WORK';

    /** What a placeholder contains is only known in a run */
    private const PLACEHOLDER = '/\{\{.*?\}\}/s';

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly AdminNumbers $numbers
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
        $messages = [];
        $definition = $subject->getDefinition();
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $config = (array) ($step['config'] ?? []);
            $problems = match ($step['type'] ?? null) {
                Definition::STEP_ACTION => $this->checkAction(
                    (string) ($step['action'] ?? ''),
                    $config,
                    // The items of a loop bring records of their own
                    $definition->getLoopOf($stepKey) === null ? (string) $subject->getEntityType() : null
                ),
                Definition::STEP_APPROVAL => array_filter(
                    ['notify_emails' => $this->checkEmails($config['notify_emails'] ?? '')]
                ),
                default => [],
            };
            foreach ($problems as $field => $problem) {
                $messages[] = ValidationMessage::error(self::CODE, $problem, $stepKey, field: (string) $field);
            }
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string> field => what is wrong
     */
    private function checkAction(string $code, array $config, ?string $recordType): array
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        $problems = $action instanceof ChecksConfigInterface ? $action->findConfigProblems($config) : [];
        if ($recordType === null && $action instanceof ExtendedRetryInterface
            && ($config[ExtendedRetryInterface::RETRY_WINDOW] ?? null) === ExtendedRetryInterface::RETRY_DAY
        ) {
            $problems[ExtendedRetryInterface::RETRY_WINDOW] = (string) __(
                'A loop can only retry an item once, right away. Choose the standard setting or move this step outside.'
            );
        }
        $form = $action instanceof ActionMetadataInterface ? $action->getConfigForm() : [];
        $config += array_column($form, 'default', 'name');
        foreach ($form as $field) {
            $name = (string) ($field['name'] ?? '');
            $value = $config[$name] ?? '';
            if (isset($problems[$name]) || !ConfigForm::isShown($field, $config)) {
                continue;
            }
            $problem = ($field['format'] ?? null) === 'emails'
                ? $this->checkEmails($value)
                : $this->checkNumber($field, $value);
            if (isset($field['record']) && $recordType !== null && $recordType !== $field['record']
                && (!is_string($value) || trim($value) === '')
            ) {
                $problem = (string) ($field['without_record'] ?? __('"%1" is missing.', $field['label'] ?? $name));
            }
            if ($problem !== null) {
                $problems[$name] = $problem;
            }
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $field "kind" stands for a text that may also be a variable
     */
    private function checkNumber(array $field, mixed $value): ?string
    {
        $type = $field['type'] ?? '';
        if (!in_array($type, ['number', 'integer'], true) && !in_array($field['kind'] ?? '', ['number', 'money'], true)
            || !is_string($value) || trim($value) === '' || is_numeric($value)
            || str_contains($value, '{{') || str_contains($value, '{%')
        ) {
            return null;
        }
        return (string) __(
            '"%1" needs a number like %2, not "%3".',
            __((string) ($field['label'] ?? '')),
            $type === 'integer' ? '12' : $this->numbers->getExample(),
            $value
        );
    }

    private function checkEmails(mixed $list): ?string
    {
        $list = is_array($list) ? implode(',', array_filter($list, 'is_string')) : (string) $list;
        if (str_contains($list, '{%')) {
            return null;
        }
        foreach (preg_split('/[,;\s]+/', (string) preg_replace(self::PLACEHOLDER, "\0", $list)) ?: [] as $address) {
            if ($address !== '' && !str_contains($address, "\0")
                && filter_var($address, FILTER_VALIDATE_EMAIL) === false
            ) {
                return (string) __('"%1" is not an email address.', $address);
            }
        }
        return null;
    }
}
