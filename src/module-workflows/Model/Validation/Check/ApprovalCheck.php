<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Checks the approval steps of a workflow:
 *
 *  - APPROVAL_MODULE_MISSING: the module that shows them to somebody isn't there. Then
 *    there is no task manager either, so that argument is optional.
 *  - APPROVAL_BULK_REQUIRED_PAYLOAD: approving several at once can't fill in values
 *  - APPROVAL_SECRET_IN_PROMPT: the question is visible in lists and emails
 */
class ApprovalCheck implements CheckInterface
{
    public const CODE_MODULE_MISSING = 'APPROVAL_MODULE_MISSING';
    public const CODE_BULK_REQUIRED_PAYLOAD = 'APPROVAL_BULK_REQUIRED_PAYLOAD';
    public const CODE_SECRET_IN_PROMPT = 'APPROVAL_SECRET_IN_PROMPT';

    public function __construct(
        private readonly ?ApprovalTaskManagerInterface $approvalTaskManager = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        if ($definition === null) {
            return [];
        }

        $messages = [];
        foreach ($definition->getSteps() as $stepKey => $step) {
            if (($step['type'] ?? null) !== Definition::STEP_APPROVAL) {
                continue;
            }
            $stepKey = (string) $stepKey;
            $config = is_array($step['config'] ?? null) ? $step['config'] : [];

            if ($this->approvalTaskManager === null) {
                $messages[] = ValidationMessage::error(
                    self::CODE_MODULE_MISSING,
                    (string) __(
                        'Approvals need an extension that isn\'t installed: %1. Install it or remove this step.',
                        'MageOS_WorkflowsApprovals'
                    ),
                    $stepKey
                );
            }

            if (($config['allow_bulk'] ?? false) === true && $this->hasRequiredPayloadField($config)) {
                $messages[] = ValidationMessage::error(
                    self::CODE_BULK_REQUIRED_PAYLOAD,
                    (string) __(
                        'Several of these questions can be decided at once, but each one also asks for a detail that '
                        . 'has to be filled in. Only one of the two is possible.'
                    ),
                    $stepKey
                );
            }

            if ($this->referencesSecret($config['title'] ?? null)
                || $this->referencesSecret($config['instructions'] ?? null)
            ) {
                $messages[] = ValidationMessage::error(
                    self::CODE_SECRET_IN_PROMPT,
                    (string) __(
                        'The question contains a password or key. Whoever decides would read it, also in the email. '
                        . 'Remove it.'
                    ),
                    $stepKey
                );
            }
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function hasRequiredPayloadField(array $config): bool
    {
        foreach ((array) ($config['payload_fields'] ?? []) as $field) {
            if (is_array($field) && ($field['required'] ?? false) === true) {
                return true;
            }
        }
        return false;
    }

    private function referencesSecret(mixed $value): bool
    {
        return is_string($value) && Parser::usesSecrets($value);
    }
}
