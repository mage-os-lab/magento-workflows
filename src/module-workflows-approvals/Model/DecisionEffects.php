<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;

/**
 * What the workflow does after a decision, so that nobody has to decide blindly
 */
class DecisionEffects
{
    public const APPROVED = 'on_approved';
    public const REJECTED = 'on_rejected';
    public const EXPIRED = 'on_timeout';

    private const STEPS_SHOWN = 4;

    public function __construct(
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * The next steps by name, like "Cancel Order, Tell the customer"
     *
     * @param string $decision one of the constants
     */
    public function get(Definition $definition, string $stepKey, string $decision): string
    {
        $step = $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [];
        $next = $step[$decision] ?? null;
        $names = [];
        while (is_string($next) && $definition->hasStep($next) && !isset($names[$next])) {
            $step = $definition->getStep($next);
            if ($step['type'] === Definition::STEP_STOP) {
                break;
            }
            if (count($names) === self::STEPS_SHOWN) {
                return (string) __('%1 and more', implode(', ', $names));
            }
            $names[$next] = $this->stepNames->getNameIn($definition, $next);
            if (!array_key_exists('next', $step)) {
                // From here on, it depends
                return (string) __('%1, and so on', implode(', ', $names));
            }
            $next = $step['next'];
        }
        return $names === [] ? (string) __('nothing else happens') : implode(', ', $names);
    }
}
