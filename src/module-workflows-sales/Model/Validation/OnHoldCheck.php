<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Validation;

use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * A workflow puts an order on hold and takes care of it later, but one of its paths ends before that, for example
 * when nobody decides in time. A workflow that never takes care of it is meant like that: a person does.
 */
class OnHoldCheck implements CheckInterface
{
    public const CODE = 'ORDER_STAYS_ON_HOLD';

    private const HOLD = 'order.hold';
    private const ENDS_HOLD = ['order.unhold', 'order.cancel'];

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->isEnabled() ? $subject->getDefinition() : null;
        $ends = [];
        $isReleased = false;
        $seen = [];
        $open = $definition === null ? [] : array_keys(array_filter(
            $definition->getSteps(),
            static fn (array $step): bool => ($step['action'] ?? '') === self::HOLD
        ));
        while (($stepKey = array_pop($open)) !== null) {
            $stepKey = (string) $stepKey;
            // The order of an item of a loop isn't the one of the workflow
            if (isset($seen[$stepKey]) || $definition->getLoopOf($stepKey) !== null) {
                continue;
            }
            $seen[$stepKey] = true;
            if (in_array($definition->getStep($stepKey)['action'] ?? '', self::ENDS_HOLD, true)) {
                $isReleased = true;
                continue;
            }
            $edges = array_diff_key($definition->getStepEdges($stepKey), ['body' => null]);
            foreach ($edges ?: ['' => null] as $edge => $target) {
                if ($target !== null) {
                    $open[] = $target;
                } else {
                    $ends[] = [$stepKey, (string) $edge];
                }
            }
        }
        return !$isReleased ? [] : array_map(static fn (array $end): ValidationMessage => ValidationMessage::warning(
            self::CODE,
            (string) match ($end[1]) {
                'on_timeout' => __(
                    'If the time runs out here, the workflow ends and the order stays on hold until somebody releases it.'
                ),
                default => __(
                    'One path ends here while the order is on hold. It stays on hold until somebody releases it.'
                ),
            },
            $end[0],
            $end[1] ?: null
        ), $ends);
    }
}
