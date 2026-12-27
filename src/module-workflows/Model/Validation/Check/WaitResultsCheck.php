<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\StepReferences;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/** Keep unfinished drafts editable. Check the actual paths when testing or turning on. */
class WaitResultsCheck implements CheckInterface
{
    public const CODE_EXPIRED = 'WAIT_EXPIRED_RESULT';

    /** @inheritDoc */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if (!$subject->isEnabled() && !$context->isDryRun()) {
            return [];
        }
        $messages = [];
        $definition = $subject->getDefinition();
        if ($definition === null) {
            return [];
        }
        foreach ($definition->getSteps() as $key => $step) {
            $expired = $definition->getExpiredResults((string) $key);
            if ($expired === []) {
                continue;
            }
            foreach (StepReferences::byField($step) as $field => $paths) {
                foreach ($paths as $path) {
                    $source = explode('.', $path, 3)[1];
                    if (isset($expired[$source])) {
                        $messages[] = ValidationMessage::error(
                            self::CODE_EXPIRED,
                            (string) __('Repeat “%1” after the wait and use its new result.', $source),
                            (string) $key,
                            field: (string) $field
                        );
                        break;
                    }
                }
            }
        }
        return $messages;
    }
}
