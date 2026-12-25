<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WaitLimit;

/**
 * Refuses a wait that is longer than the shop allows. A run would go on earlier
 * than the merchant expects, with a tag or a price that should have stayed.
 */
class WaitLimitCheck implements CheckInterface
{
    public const CODE_WAIT_TOO_LONG = 'WAIT_TOO_LONG';

    public function __construct(
        private readonly WaitLimit $waitLimit
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->isEnabled() ? $subject->getDefinition() : null;
        $messages = [];
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            $config = is_array($step['config'] ?? null) ? $step['config'] : [];
            $duration = match ($step['type'] ?? null) {
                Definition::STEP_DELAY => $config['duration'] ?? null,
                Definition::STEP_WAIT, Definition::STEP_APPROVAL => $config['timeout'] ?? null,
                default => null,
            };
            if (is_string($duration) && $this->waitLimit->isTooLong($duration, !empty($config['business_days']))) {
                $messages[] = ValidationMessage::error(
                    self::CODE_WAIT_TOO_LONG,
                    (string) __(
                        'A step can wait for %1 days at most. Choose a shorter time.',
                        $this->waitLimit->getDays()
                    ),
                    (string) $stepKey
                );
            }
        }
        return $messages;
    }
}
