<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\TriggerDescriberInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\Duration;
use MageOS\Workflows\Model\Engine\FanOutExpander;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedEntityCombine;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Describes a workflow in one sentence:
 *
 * "When Order Created, if 2 conditions, then: Add Order Comment, wait 1 hour, stop."
 *
 * It is part of a list, so what it can't read is left out instead of failing.
 */
class PlainLanguageRenderer
{
    private const MAX_STEPS = 25;

    /**
     * @param array<string, TriggerDescriberInterface> $triggerDescribers trigger type => describer
     */
    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly RelationPool $relationPool,
        private readonly array $triggerDescribers = []
    ) {
    }

    /**
     * @param int[] $websiteIds
     */
    public function getNextStart(string $triggerType, string $triggerRef, array $websiteIds): ?\DateTimeImmutable
    {
        return ($this->triggerDescribers[$triggerType] ?? null)?->getNextStart($triggerRef, $websiteIds);
    }

    public function render(WorkflowInterface $workflow): string
    {
        return $this->renderFromFields(
            $workflow->getTriggerType(),
            $workflow->getTriggerRef(),
            $workflow->getEntityType(),
            $workflow->getConditionsSerialized(),
            $workflow->getDefinition(),
            $workflow->getFanOut(),
            $workflow->getAggregation()
        );
    }

    /**
     * What starts a workflow: "Order Created", "Every day at 9:00 AM"
     */
    public function describeStart(string $triggerType, string $triggerRef, string $entityType): string
    {
        $describer = $this->triggerDescribers[$triggerType] ?? null;

        return $describer !== null && $triggerRef !== ''
            ? $describer->describe($triggerRef)
            : $this->resolveTriggerLabel($triggerType, $triggerRef, $entityType);
    }

    /**
     * Primitive-typed entry point so callers (e.g. a grid column reading raw row data) don't
     * need to hydrate a full WorkflowInterface just to render the summary.
     *
     * An aggregated workflow (non-null $aggregationJson, 05) renders in plain
     * batch language — "Every day at 09:00, as one digest: …" — instead of the
     * per-entity "When … then …" framing.
     */
    public function renderFromFields(
        string $triggerType,
        string $triggerRef,
        string $entityType,
        ?string $conditionsSerialized,
        string $definitionJson,
        ?string $fanOut = null,
        ?string $aggregationJson = null
    ): string {
        $batchPrefix = $this->batchCadence($aggregationJson);
        if ($batchPrefix !== '') {
            return $this->renderBatchSentence($batchPrefix, $conditionsSerialized, $definitionJson);
        }

        $describer = $this->triggerDescribers[$triggerType] ?? null;
        if ($describer !== null && $triggerRef !== '') {
            $sentence = $describer->describe($triggerRef);
            if ($entityType !== WorkflowInterface::ENTITY_TYPE_NONE) {
                $sentence .= (string) __(', for each %1', $this->entityLabel($entityType));
            }
        } else {
            $sentence = (string) __('When %1', $this->resolveTriggerLabel($triggerType, $triggerRef, $entityType));
        }

        // Fan-out leads with the per-target phrasing (the single most important
        // comprehension detail — a merchant who reads this as "runs once" is
        // surprised in the worst way): "for each of <relation> (up to N)".
        $fanOutClause = $this->renderFanOutClause($fanOut);
        if ($fanOutClause !== '') {
            $sentence .= (string) __(', %1', $fanOutClause);
        }

        $conditionCount = $this->countConditions($conditionsSerialized);
        $relationClause = $this->renderRelationClause($conditionsSerialized);
        if ($conditionCount > 0) {
            $sentence .= (string) ($conditionCount === 1
                ? __(', if %1 condition', $conditionCount)
                : __(', if %1 conditions', $conditionCount));
            if ($relationClause !== '') {
                $sentence .= (string) __(' and %1', $relationClause);
            }
        } elseif ($relationClause !== '') {
            // A bare existence check (the flagship guest node) carries no
            // attribute leaves, so the count is 0 — describe it explicitly
            // rather than dropping the whole condition clause.
            $sentence .= (string) __(', if %1', $relationClause);
        }

        $steps = $this->renderSteps($definitionJson);
        if ($steps !== []) {
            $sentence .= (string) __(', then: %1', implode(', ', $steps));
        }

        return $sentence . '.';
    }

    /**
     * "for each of <relation label> (up to N)" — the fan-out per-target lead.
     * Returns '' when the workflow does not fan out or the clause is unreadable.
     * When no per-workflow cap is set, the global default is shown so the
     * sentence always renders a number (the cap is the load-bearing detail).
     */
    private function renderFanOutClause(?string $fanOut): string
    {
        if ($fanOut === null || trim($fanOut) === '') {
            return '';
        }
        $config = json_decode($fanOut, true);
        $code = is_array($config) ? trim((string) ($config['relation'] ?? '')) : '';
        if ($code === '') {
            return '';
        }
        $label = $this->relationPool->has($code) ? $this->relationPool->get($code)->getLabel() : $code;
        $cap = (is_array($config) && isset($config['cap']) && (int) $config['cap'] > 0)
            ? (int) $config['cap']
            : FanOutExpander::DEFAULT_FAN_OUT_CAP;

        return (string) __('for each of %1 (up to %2)', $label, $cap);
    }

    /**
     * Batch phrasing for aggregated workflows: "<cadence>, as one digest, for
     * everything that matches <N conditions>: <actions>."
     */
    private function renderBatchSentence(string $cadence, ?string $conditionsSerialized, string $definitionJson): string
    {
        $conditionCount = $this->countConditions($conditionsSerialized);
        $sentence = (string) __('%1, as one digest', $cadence);
        if ($conditionCount > 0) {
            $sentence .= (string) ($conditionCount === 1
                ? __(', for everything that matches %1 condition', $conditionCount)
                : __(', for everything that matches %1 conditions', $conditionCount));
        } else {
            $sentence .= (string) __(', for everything');
        }

        $steps = $this->renderSteps($definitionJson);
        if ($steps !== []) {
            $sentence .= (string) __(', then: %1', implode(', ', $steps));
        }

        return $sentence . '.';
    }

    /**
     * When a digest is made. '' for a malformed column, so the caller falls back
     * to per-entity phrasing rather than throwing in a grid row.
     */
    private function batchCadence(?string $aggregationJson): string
    {
        if ($aggregationJson === null || trim($aggregationJson) === '') {
            return '';
        }
        try {
            $config = \MageOS\Workflows\Model\Aggregation\AggregationConfig::fromJson($aggregationJson);
        } catch (\InvalidArgumentException $e) {
            return '';
        }
        if ($config === null) {
            return '';
        }

        $window = $config->getWindow();
        $type = $config->getWindowType();
        if ($config->isCollected() || $type === null) {
            return (string) __('On a schedule');
        }
        if ($type === \MageOS\Workflows\Model\Aggregation\AggregationConfig::WINDOW_INTERVAL) {
            $duration = $config->getDuration();
            return (string) match ($duration) {
                null => __('At an interval'),
                'PT1H' => __('Every hour'),
                'P1D' => __('Every day'),
                'P1W' => __('Every week'),
                default => __('Every %1', Duration::toText($duration)),
            };
        }
        $describer = $this->triggerDescribers[WorkflowInterface::TRIGGER_TYPE_SCHEDULE] ?? null;

        return $describer?->describe((string) $config->getCron()) ?? (string) __('On a schedule');
    }

    private function resolveTriggerLabel(string $triggerType, string $triggerRef, string $entityType): string
    {
        if ($triggerType === WorkflowInterface::TRIGGER_TYPE_EVENT) {
            foreach ($this->triggerRegistry->getAll() as $trigger) {
                if (($trigger['event'] ?? null) === $triggerRef) {
                    return (string) __($trigger['label']);
                }
            }
            return $triggerRef !== ''
                ? (string) __('"%1" occurs', $triggerRef)
                : (string) __('an event occurs');
        }
        if ($triggerType === WorkflowInterface::TRIGGER_TYPE_SCHEDULE) {
            return $triggerRef !== ''
                ? (string) __('on schedule "%1"', $triggerRef)
                : (string) __('on schedule');
        }
        if ($triggerType === WorkflowInterface::TRIGGER_TYPE_MANUAL) {
            return $entityType === WorkflowInterface::ENTITY_TYPE_NONE
                ? (string) __('manually run')
                : (string) __('manually run on %1', $this->entityLabel($entityType));
        }
        return $triggerRef !== '' ? $triggerRef : (string) __('an event occurs');
    }

    private function entityLabel(string $entityType): string
    {
        $label = $this->triggerRegistry->getEntity($entityType)['label'] ?? null;
        if ($label !== null) {
            return (string) __($label);
        }
        return $entityType !== '' ? $entityType : (string) __('record');
    }

    /**
     * conditions_serialized shares the Magento\Rule condition-tree shape (salesrule/catalogrule
     * lineage): a combine node with a "conditions" array of child nodes; leaves carry
     * "attribute". No formal schema is exposed as peer context here, so this is best-effort --
     * an unrecognized/legacy shape degrades to a count of 0 rather than throwing.
     */
    private function countConditions(?string $conditionsSerialized): int
    {
        if ($conditionsSerialized === null || trim($conditionsSerialized) === '') {
            return 0;
        }
        $tree = json_decode($conditionsSerialized, true);
        if (!is_array($tree)) {
            return 0;
        }
        return $this->countLeaves($tree);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function countLeaves(array $node): int
    {
        if (isset($node['attribute'])) {
            return 1;
        }
        $count = 0;
        foreach ($node['conditions'] ?? [] as $child) {
            if (is_array($child)) {
                $count += $this->countLeaves($child);
            }
        }
        return $count;
    }

    /**
     * Describe the RelatedEntity existence nodes in a condition tree, e.g.
     * "a customer account matching the order email does not exist". Joined by
     * "and" and appended to the condition clause so the flagship guest check
     * (childless NOT EXISTS, zero attribute leaves) still reads in plain
     * language. Returns '' when the tree has no relation nodes.
     */
    private function renderRelationClause(?string $conditionsSerialized): string
    {
        if ($conditionsSerialized === null || trim($conditionsSerialized) === '') {
            return '';
        }
        $tree = json_decode($conditionsSerialized, true);
        if (!is_array($tree)) {
            return '';
        }
        $phrases = [];
        $this->collectRelationPhrases($tree, $phrases);
        return implode((string) __(' and '), $phrases);
    }

    /**
     * @param array<string, mixed> $node
     * @param string[] $phrases
     */
    private function collectRelationPhrases(array $node, array &$phrases): void
    {
        if (($node['type'] ?? null) === RelatedEntityCombine::class) {
            $phrase = $this->relationPhrase($node);
            if ($phrase !== '') {
                $phrases[] = $phrase;
            }
        }
        foreach ($node['conditions'] ?? [] as $child) {
            if (is_array($child)) {
                $this->collectRelationPhrases($child, $phrases);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function relationPhrase(array $node): string
    {
        $code = trim((string) ($node['relation'] ?? ''));
        if ($code === '') {
            return '';
        }
        $label = $this->relationPool->has($code) ? $this->relationPool->get($code)->getLabel() : $code;
        // EXISTS is value 1; NOT EXISTS is value 0 (absent value = EXISTS).
        $exists = !array_key_exists('value', $node) || (string) $node['value'] !== '0';
        return (string) ($exists ? __('%1 exists', $label) : __('%1 does not exist', $label));
    }

    /**
     * @return string[]
     */
    private function renderSteps(string $definitionJson): array
    {
        try {
            $definition = Definition::fromJson($definitionJson);
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        $entry = $definition->getEntryKey();
        if ($entry === null) {
            return [];
        }

        $visited = [];
        return $this->renderChain($definition, $entry, $visited);
    }

    /**
     * Walk one chain of steps. $visited is shared across the whole render
     * (including nested "otherwise" chains) so cycles and diamonds terminate
     * and the global MAX_STEPS budget holds.
     *
     * @param array<string, true> $visited
     * @return string[]
     */
    private function renderChain(Definition $definition, ?string $key, array &$visited): array
    {
        $summaries = [];
        while ($key !== null && !isset($visited[$key]) && count($visited) < self::MAX_STEPS) {
            $visited[$key] = true;
            if (!$definition->hasStep($key)) {
                break;
            }
            $step = $definition->getStep($key);
            $edges = $definition->getStepEdges($key);

            switch ($step['type'] ?? null) {
                case Definition::STEP_ACTION:
                    $summaries[] = $this->renderActionStep($step);
                    $key = $edges['next'];
                    break;
                case Definition::STEP_DELAY:
                    $summaries[] = $this->renderDelayStep($step);
                    $key = $edges['next'];
                    break;
                case Definition::STEP_BRANCH:
                    $summaries[] = $this->renderBranchStep($definition, $step, $edges, $visited);
                    $key = $edges['on_true'];
                    break;
                case Definition::STEP_WAIT:
                    $summaries[] = $this->renderWaitStep($step);
                    $key = $edges['on_event'] ?? $edges['on_timeout'];
                    break;
                case Definition::STEP_SWITCH:
                    $summaries[] = $this->renderSwitchStep($edges);
                    $key = $this->firstSwitchTarget($edges);
                    break;
                case Definition::STEP_APPROVAL:
                    // All three outcomes render inline, so the main chain ends here.
                    $summaries[] = $this->renderApprovalStep($definition, $step, $edges, $visited);
                    $key = null;
                    break;
                case Definition::STEP_FOREACH:
                    if (($step['config']['stop_on_overflow'] ?? false) === true) {
                        $summaries[] = (string) __('stop if the list exceeds the item limit');
                    }
                    $summaries[] = $this->renderLoopStep($definition, $edges, $visited);
                    $key = $edges['next'];
                    break;
                case Definition::STEP_STOP:
                    $summaries[] = (string) __('stop');
                    $key = null;
                    break;
                default:
                    $summaries[] = (string) __('unknown step');
                    $key = null;
                    break;
            }
        }

        return $summaries;
    }

    /**
     * @param array<string, mixed> $step
     */
    private function renderActionStep(array $step): string
    {
        $code = (string) ($step['action'] ?? '');
        if ($code !== '' && $this->actionPool->has($code)) {
            $action = $this->actionPool->get($code);
            if ($action instanceof ActionMetadataInterface) {
                return $action->getLabel();
            }
        }
        return $code !== '' ? $code : (string) __('run an action');
    }

    /**
     * @param array<string, mixed> $step
     */
    private function renderDelayStep(array $step): string
    {
        $duration = (string) ($step['config']['duration'] ?? '');
        return (string) __('wait %1', Duration::toText($duration));
    }

    /**
     * Legacy shape (on_false null — everything the v1 form assembler emits)
     * renders byte-identically to the pre-relocation output. A non-null
     * on_false renders its chain inline as "otherwise: …".
     *
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @param array<string, true> $visited
     */
    private function renderBranchStep(Definition $definition, array $step, array $edges, array &$visited): string
    {
        $serialized = $step['conditions_serialized'] ?? null;
        $serialized = is_string($serialized) ? $serialized : null;
        $count = $this->countConditions($serialized);
        $relationClause = $this->renderRelationClause($serialized);

        $condition = match (true) {
            $count === 0 && $relationClause !== '' => (string) __('if %1', $relationClause),
            $count === 0 => (string) ($edges['on_false'] === null ? __('check a condition') : __('always')),
            $count === 1 => (string) __('if %1 more condition still holds', $count),
            default => (string) __('if %1 more conditions still hold', $count),
        };
        if ($count > 0 && $relationClause !== '') {
            $condition .= (string) __(' and %1', $relationClause);
        }
        if ($edges['on_false'] === null) {
            return $condition;
        }
        $otherwise = $this->renderChain($definition, $edges['on_false'], $visited);
        if ($otherwise === []) {
            return $condition;
        }
        return (string) __('%1 (otherwise: %2)', $condition, implode(', ', $otherwise));
    }

    /**
     * @param array<string, mixed> $step
     */
    private function renderWaitStep(array $step): string
    {
        $event = (string) ($step['config']['event'] ?? '');
        $timeout = (string) ($step['config']['timeout'] ?? '');
        if ($event === '') {
            return (string) __('wait for an event');
        }
        if ($timeout === '') {
            return (string) __('wait for "%1"', $event);
        }
        return (string) __('wait for "%1" up to %2', $event, Duration::toText($timeout));
    }

    /**
     * "for each item: Hold Order, Send Email"; the walk continues after the loop
     *
     * @param array<string, ?string> $edges
     * @param array<string, true> $visited
     */
    private function renderLoopStep(Definition $definition, array $edges, array &$visited): string
    {
        $inside = $this->renderChain($definition, $edges['body'], $visited);
        return $inside === []
            ? (string) __('go through a list')
            : (string) __('for each item in a list (%1)', implode(', ', $inside));
    }

    /**
     * "wait up to 3 days for a decision (role: sales_managers): if approved → …, if
     * rejected → …, if no decision by then → …"
     *
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @param array<string, true> $visited
     */
    private function renderApprovalStep(Definition $definition, array $step, array $edges, array &$visited): string
    {
        $timeout = (string) ($step['config']['timeout'] ?? '');
        $role = trim((string) ($step['config']['assignee_role'] ?? ''));

        $lead = $timeout === ''
            ? (string) __('wait for a decision')
            : (string) __('wait up to %1 for a decision', Duration::toText($timeout));
        if ($role !== '') {
            $lead .= (string) __(' (role: %1)', $role);
        }
        if (!empty($step['config']['assignee_user'])) {
            $lead .= (string) __(' (by %1)', $step['config']['assignee_user']);
        }

        return (string) __(
            '%1: if approved → %2, if rejected → %3, if no decision by then → %4',
            $lead,
            $this->renderOutcome($definition, $edges['on_approved'] ?? null, $visited),
            $this->renderOutcome($definition, $edges['on_rejected'] ?? null, $visited),
            $this->renderOutcome($definition, $edges['on_timeout'] ?? null, $visited)
        );
    }

    /**
     * One approval outcome edge: its continuation chain, or "the workflow ends"
     * when the edge is null (a legal author choice for on_timeout).
     *
     * @param array<string, true> $visited
     */
    private function renderOutcome(Definition $definition, ?string $key, array &$visited): string
    {
        if ($key === null) {
            return (string) __('the workflow ends');
        }
        $chain = $this->renderChain($definition, $key, $visited);
        return $chain === [] ? (string) __('the workflow ends') : implode(', ', $chain);
    }

    /**
     * @param array<string, ?string> $edges getStepEdges output: case:<key> entries + default
     */
    private function renderSwitchStep(array $edges): string
    {
        $caseKeys = [];
        foreach ($edges as $edge => $target) {
            if (str_starts_with($edge, 'case:')) {
                $caseKeys[] = substr($edge, strlen('case:'));
            }
        }
        $count = count($caseKeys);
        return (string) ($count === 1
            ? __('first match of %1 case (%2)', $count, implode(', ', $caseKeys))
            : __('first match of %1 cases (%2)', $count, implode(', ', $caseKeys)));
    }

    /**
     * Primary continuation of a switch for the one-line summary: the first
     * case's target, falling back to the default edge.
     *
     * @param array<string, ?string> $edges
     */
    private function firstSwitchTarget(array $edges): ?string
    {
        foreach ($edges as $edge => $target) {
            if (str_starts_with($edge, 'case:') && $target !== null) {
                return $target;
            }
        }
        return $edges['default'] ?? null;
    }
}
