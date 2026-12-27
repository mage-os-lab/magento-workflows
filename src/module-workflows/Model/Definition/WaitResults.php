<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

/**
 * A published delay ends the lifetime of a lookup, a report or a list total.
 * Earlier results stay in the run history, even when the version hasn't changed.
 */
class WaitResults
{
    /** @param array<string, mixed> $step */
    public static function expires(array $step): bool
    {
        $code = $step['action'] ?? null;
        return ($step['type'] ?? '') === Definition::STEP_ACTION && is_string($code)
            && (str_starts_with($code, 'data.') || in_array($code, ['flow.sum', 'flow.count'], true));
    }

    /**
     * Carry the sources and the subset that crossed a wait along the graph.
     * At a join a result must be safe on every route that could supply it.
     * A wait on a sibling route can't expire a lookup it never saw.
     *
     * @return array<string|int, array<string|int, true>> by consuming step, then source
     */
    public static function expiredByStep(Definition $definition): array
    {
        $waits = [];
        foreach ($definition->getSteps() as $key => $step) {
            if ($step['type'] === Definition::STEP_DELAY && !empty($step['config']['follow_changes'])) {
                $waits[$key] = true;
            }
        }
        if ($waits === []) {
            return [];
        }

        $seen = $expired = [];
        foreach ($definition->getRunOrder() as $key) {
            $sources = $seen[$key] ?? [];
            unset($seen[$key]);
            if (self::expires($definition->getStep($key))) {
                $sources[$key] = true;
            }
            if ($sources === []) {
                continue;
            }
            $gone = isset($waits[$key]) ? $sources : ($expired[$key] ?? []);
            foreach ($definition->getStepEdges($key) as $target) {
                if ($target !== null) {
                    $seen[$target] = ($seen[$target] ?? []) + $sources;
                    if ($gone !== []) {
                        $expired[$target] = ($expired[$target] ?? []) + $gone;
                    }
                }
            }
        }
        return $expired;
    }
}
