<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Validation;

use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsAi\Model\Provider;

/**
 * A workflow with an AI step can't be switched on without an AI provider.
 */
class ProviderCheck implements CheckInterface
{
    public const CODE_NO_PROVIDER = 'AI_NOT_SET_UP';

    public function __construct(
        private readonly Provider $provider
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
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            if (str_starts_with((string) ($step['action'] ?? ''), 'ai.')) {
                $hint = $this->provider->getSetupHint();

                return $hint === ''
                    ? []
                    : [ValidationMessage::error(self::CODE_NO_PROVIDER, $hint, (string) $stepKey)];
            }
        }
        return [];
    }
}
