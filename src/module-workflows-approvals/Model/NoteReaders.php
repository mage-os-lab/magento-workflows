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
 * Who gets to read the note about a decision, because a later step uses it. Whoever writes it
 * has to know that before.
 */
class NoteReaders
{
    public const CUSTOMER = 'customer';

    private const EMAIL = 'notify.email';

    public function __construct(
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * @param string $decision DecisionEffects::APPROVED or REJECTED
     * @return string[] CUSTOMER or a sentence that says who, empty when no later step uses the note
     */
    public function get(Definition $definition, string $stepKey, string $decision): array
    {
        $readers = [];
        foreach ($this->getStepsAfter($definition, $stepKey, $decision) as $key) {
            $step = $definition->getStep($key);
            if (!preg_match(
                '/\bsteps\.' . preg_quote($stepKey, '/') . '\.note\b/',
                (string) json_encode($step, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            )) {
                continue;
            }
            $to = ($step['action'] ?? '') === self::EMAIL ? trim((string) ($step['config']['to'] ?? '')) : '';
            $readers[] = match (true) {
                $to === '' => (string) __(
                    'The step "%1" uses this text.',
                    $this->stepNames->getNameIn($definition, $key)
                ),
                str_contains($to, '{{') => self::CUSTOMER,
                default => (string) __('%1 gets this text by email.', $to),
            };
        }
        return array_values(array_unique($readers));
    }

    /**
     * @return string[] keys of all steps that can run after the decision
     */
    private function getStepsAfter(Definition $definition, string $stepKey, string $decision): array
    {
        $open = [$definition->hasStep($stepKey) ? $definition->getStep($stepKey)[$decision] ?? null : null];
        $found = [];
        while ($open !== []) {
            $key = array_shift($open);
            if (is_string($key) && !isset($found[$key]) && $definition->hasStep($key)) {
                $found[$key] = true;
                array_push($open, ...array_values($definition->getStepEdges($key)));
            }
        }
        return array_map('strval', array_keys($found));
    }
}
