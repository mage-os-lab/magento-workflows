<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsMago\Model;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\Duration;
use MageOS\Workflows\Model\PlainLanguageRenderer;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Build a short outline from registered labels. Never echo step titles, action arguments,
 * recipients, custom event names, credentials or arbitrary values from a rule.
 */
class Outline
{
    private const LIMIT = 6;

    public function __construct(
        private readonly TriggerRegistry $triggers,
        private readonly ActionPool $actions,
        private readonly PlainLanguageRenderer $renderer
    ) {
    }

    /**
     * The whole result is replaced with one local MAGO token before it leaves the store.
     */
    public function describe(
        string $type,
        string $ref,
        ?string $conditions,
        string $json,
        bool $fanOut,
        bool $batch
    ): string {
        $parts = [$this->start($type, $ref)];
        if ($conditions !== null && $conditions !== '') {
            $parts[] = OrderCondition::describe($conditions) ?? (string) __('Check the starting conditions');
        }
        if ($fanOut) {
            $parts[] = (string) __('Repeat for each related record');
        }
        if ($batch) {
            $parts[] = (string) __('Group matching records into a batch');
        }
        try {
            $definition = Definition::fromJson($json);
            $parts[] = $this->steps($definition);
        } catch (\InvalidArgumentException) {
            $parts[] = (string) __('Open the editor to review the steps');
        }

        return implode("\n", $parts);
    }

    private function start(string $type, string $ref): string
    {
        if ($type === WorkflowInterface::TRIGGER_TYPE_SCHEDULE) {
            // A custom schedule or a hand-written expression can contain arbitrary text.
            return preg_match('~\A[0-9*/ ,\-]{9,80}\z~', $ref)
                ? $this->renderer->describeStart($type, $ref, '')
                : (string) __('On a schedule');
        }
        if ($type === WorkflowInterface::TRIGGER_TYPE_MANUAL) {
            return (string) __('Starts manually');
        }
        $label = $this->triggers->getByEvent($ref)['label'] ?? null;
        return $label === null ? (string) __('On a shop event') : (string) __($label);
    }

    /**
     * Follow reachable steps only. A single guard can be read in sequence. For a graph
     * with alternate paths the actions are possibilities, not a series of instructions.
     */
    private function steps(Definition $definition): string
    {
        $pending = [$definition->getEntryKey()];
        $seen = $labels = [];
        $alternatives = false;
        while ($pending && count($labels) < self::LIMIT) {
            $key = array_shift($pending);
            if ($key === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $step = $definition->getStep($key);
            $edges = $definition->getStepEdges($key);
            $type = $step['type'] ?? '';
            $guard = $type === Definition::STEP_BRANCH && $edges['on_false'] === null && $edges['on_true'] !== null;
            $alternatives = $alternatives || ($type === Definition::STEP_BRANCH && !$guard)
                || in_array($type, [
                    Definition::STEP_SWITCH,
                    Definition::STEP_WAIT,
                    Definition::STEP_APPROVAL,
                    Definition::STEP_FOREACH,
                ], true);
            $labels[] = match ($type) {
                Definition::STEP_ACTION => $this->action($step['action'] ?? ''),
                Definition::STEP_DELAY => $this->delay($step['config']['duration'] ?? ''),
                Definition::STEP_BRANCH => $guard
                    ? OrderCondition::describe($step['conditions_serialized'] ?? '') ?? (string) __('Check conditions')
                    : (string) __('Choose a path by condition'),
                Definition::STEP_WAIT => (string) __('Wait for an event'),
                Definition::STEP_APPROVAL => (string) __('Ask for approval'),
                Definition::STEP_SWITCH => (string) __('Choose between several paths'),
                Definition::STEP_FOREACH => (string) __('Repeat for each item'),
                Definition::STEP_STOP => (string) __('Stop'),
                default => (string) __('Review this step in the editor'),
            };
            foreach ($edges as $next) {
                if ($next !== null && !isset($seen[$next])) {
                    $pending[] = $next;
                }
            }
        }
        if (!$labels) {
            return (string) __('No steps yet');
        }
        // Paths that meet again leave steps behind that are already listed
        if (array_diff_key(array_flip($pending), $seen)) {
            $labels[] = (string) __('More steps in the editor');
        }
        return $alternatives
            ? (string) __('Depending on the path, steps can include %1.', implode(', ', $labels))
            : implode("\n", $labels);
    }

    private function action(string $code): string
    {
        $action = $this->actions->has($code) ? $this->actions->get($code) : null;

        return $action instanceof ActionMetadataInterface
            ? $action->getLabel()
            : (string) __('Review a custom action');
    }

    private function delay(string $duration): string
    {
        return preg_match('/\AP[0-9YMWDTHS]{1,30}\z/', $duration)
            ? (string) __('Wait %1', Duration::toText($duration))
            : (string) __('Wait for an interval');
    }
}
