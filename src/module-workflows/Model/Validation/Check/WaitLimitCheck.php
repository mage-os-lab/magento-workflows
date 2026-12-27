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
    public const CODE_PATH_TOO_LONG = 'WAIT_PATH_TOO_LONG';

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
        if ($definition === null) {
            return [];
        }
        $messages = $seconds = [];
        $hasFollowingWait = false;
        $days = $this->waitLimit->getDays();
        foreach ($definition->getSteps() as $stepKey => $step) {
            $config = is_array($step['config'] ?? null) ? $step['config'] : [];
            $duration = match ($step['type'] ?? null) {
                Definition::STEP_DELAY => $config['duration'] ?? null,
                Definition::STEP_WAIT, Definition::STEP_APPROVAL => $config['timeout'] ?? null,
                default => null,
            };
            if (!is_string($duration)) {
                continue;
            }
            $length = $this->waitLimit->seconds($duration, !empty($config['business_days']));
            if ($step['type'] === Definition::STEP_DELAY) {
                $seconds[$stepKey] = $length;
                $hasFollowingWait = $hasFollowingWait || !empty($config['follow_changes']);
            }
            if ($length > $days * 86400) {
                $messages[] = ValidationMessage::error(
                    self::CODE_WAIT_TOO_LONG,
                    (string) __(
                        'A step can wait for %1 days at most. Choose a shorter time.',
                        $days
                    ),
                    (string) $stepKey
                );
            }
        }
        return $messages !== [] || !$hasFollowingWait ? $messages : $this->checkPaths($definition, $seconds);
    }

    /**
     * Track the longest arrival and the longest arrival that has already opted in.
     * A pinned path can be longer than a following path at a join. It only counts
     * against the path limit if it reaches a following delay later on.
     *
     * @param array<string|int, int> $seconds
     * @return ValidationMessage[]
     */
    private function checkPaths(Definition $definition, array $seconds): array
    {
        $entry = $definition->getEntryKey();
        if ($entry === null) {
            return [];
        }
        $days = $this->waitLimit->getPathDays();
        $longest = [$entry => 0];
        $following = $messages = [];
        foreach ($definition->getRunOrder() as $key) {
            if (!isset($longest[$key])) {
                continue;
            }
            $length = $seconds[$key] ?? 0;
            $total = $longest[$key] + $length;
            $tracked = isset($following[$key]) ? $following[$key] + $length : null;
            if (isset($seconds[$key]) && !empty($definition->getStep($key)['config']['follow_changes'])) {
                $tracked = $total;
            }
            if ($tracked !== null && $tracked > $days * 86400) {
                $messages[] = ValidationMessage::error(
                    self::CODE_PATH_TOO_LONG,
                    (string) __(
                        'Timed waits on this path add up to more than %1 days. Shorten a wait or use a schedule.',
                        $days
                    ),
                    $key,
                    field: 'duration'
                );
                continue; // Point to the first step crossing the limit.
            }
            foreach ($definition->getStepEdges($key) as $target) {
                if ($target === null) {
                    continue;
                }
                $longest[$target] = max($longest[$target] ?? 0, $total);
                if ($tracked !== null) {
                    $following[$target] = max($following[$target] ?? 0, $tracked);
                }
            }
        }
        return $messages;
    }
}
