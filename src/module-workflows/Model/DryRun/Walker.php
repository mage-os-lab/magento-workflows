<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfiguredOutputInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\EndsRunInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Engine\LoopBudget;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Variable\ReadableConfig;
use MageOS\Workflows\Model\Variable\VariableResolver;

/**
 * Tests a definition step by step, like the {@see Executor}
 * runs it: with the same conditions, texts, delays and edges, but simulate() instead of
 * execute(). A change to a run*Step() method there usually needs one here.
 *
 * What is different on purpose:
 *  - delays and waits only say how long they take
 *  - where the way on isn't known, because it depends on an event, a decision or a
 *    condition that can't be checked, the test takes all of them
 *  - it goes on after a step that would fail, to find all problems at once
 *  - loops only show their first items
 *  - secrets are shown by name
 */
class Walker
{
    private const LOOP_ITEMS_SHOWN = 10;

    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly VariableResolver $variableResolver,
        private readonly ActionPool $actionPool,
        private readonly DelayCalculator $delayCalculator,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoopItems $loopItems,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly SimulatedChanges $simulatedChanges,
        private readonly TimezoneInterface $timezone,
        private readonly RecordAccess $recordAccess,
        private readonly SecretMask $secretMask
    ) {
    }

    /**
     * Walk the definition from $entryKey and assemble the flat trace.
     *
     * @return array{steps: TraceStep[], truncated: bool}
     */
    public function walk(
        Definition $definition,
        ExecutionContext $ctx,
        string $entityType,
        string $entryKey,
        int $maxDistinctSteps
    ): array {
        $explorer = new PathExplorer($maxDistinctSteps);
        $explorer->seed($entryKey);
        return $this->explore($explorer, $definition, $ctx, $entityType);
    }

    /**
     * Fill in what the steps before this one leave behind, in a loop for its first item.
     * Conditions don't count here: a step can be looked at with any record.
     */
    public function walkTo(string $stepKey, Definition $definition, ExecutionContext $ctx, string $entityType): void
    {
        $loops = $definition->getEnclosingLoops($stepKey);
        foreach ($definition->getStepsBefore($stepKey) as $key) {
            if (in_array($key, $loops, true)) {
                $items = $this->loopItems->getItems($definition->getStep($key), $ctx, $entityType)['items'];
                $ctx->enterItem(0, $items[0] ?? []);
            } elseif (in_array($definition->getLoopOf($key), [null, ...$loops], true)) {
                $this->evaluate(new Visit($key, '', false), $definition, $ctx, $entityType, $definition->getStep($key));
            }
        }
        $ctx->hideResults($definition->getExpiredResults($stepKey));
        $code = (string) ($definition->getStep($stepKey)['action'] ?? '');
        if ($this->actionPool->has($code)) {
            $this->chooseRecord($this->actionPool->get($code), $ctx, $entityType);
        }
    }

    /**
     * The record of the current item, or else that of the workflow. A test shows it, so it takes the permission to
     * see it, whatever kind of record the workflow is about.
     *
     * @throws AuthorizationException
     * @throws MissingRecordException when the item has none
     */
    private function chooseRecord(
        ActionInterface|SimulateableActionInterface $action,
        ExecutionContext $ctx,
        string $entityType
    ): void {
        $types = $action instanceof ActionMetadataInterface ? $action->getApplicableEntities() : [];
        $item = $ctx->getIteration() === null ? null : $this->loopItems->itemFor($types, $ctx);
        $itemTypes = is_array($item) ? array_intersect($types, $this->loopItems->getRecordTypes($item)) : [];
        $isOwn = $itemTypes === [] && in_array($entityType, $types, true);
        foreach ($isOwn ? [$entityType] : ($itemTypes ?: $types) as $type) {
            $this->recordAccess->assertAllowed($type);
        }
        if ($ctx->getIteration() !== null) {
            $ctx->setItemEntityId($this->loopItems->getRecordId($types, $item, $entityType));
        }
    }

    /**
     * @return array{steps: TraceStep[], truncated: bool}
     */
    private function explore(
        PathExplorer $explorer,
        Definition $definition,
        ExecutionContext $ctx,
        string $entityType,
        ?LoopBudget $budget = null
    ): array {
        while (($visit = $explorer->next()) !== null) {
            $step = $definition->getStep($visit->getStepKey());
            $evaluation = $this->evaluate($visit, $definition, $ctx, $entityType, $step, $budget);
            $explorer->place(
                $visit,
                $evaluation['step'],
                $evaluation['edges'],
                $evaluation['production_stops']
            );
            $explorer->append($evaluation['item_steps'] ?? []);
        }

        return ['steps' => $explorer->getSteps(), 'truncated' => $explorer->isTruncated()];
    }

    /**
     * @param array<string, mixed> $step raw step node
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool, item_steps?: TraceStep[]}
     */
    private function evaluate(
        Visit $visit,
        Definition $definition,
        ExecutionContext $ctx,
        string $entityType,
        array $step,
        ?LoopBudget $budget = null
    ): array {
        $edges = $definition->getStepEdges($visit->getStepKey());
        $ctx->hideResults($definition->getExpiredResults($visit->getStepKey()));
        $this->simulatedChanges->enter(
            $ctx,
            $visit->getStepKey(),
            $definition->getStepsBefore($visit->getStepKey())
        );

        $evaluation = match ($step['type'] ?? null) {
            Definition::STEP_ACTION => $this->evaluateAction($visit, $definition, $ctx, $entityType, $step, $edges),
            Definition::STEP_DELAY => $this->evaluateDelay($visit, $ctx, $step, $edges),
            Definition::STEP_WAIT => $this->evaluateWait($visit, $ctx, $step, $edges),
            Definition::STEP_APPROVAL => $this->evaluateApproval($visit, $ctx, $step, $edges),
            Definition::STEP_BRANCH => $this->evaluateBranch($visit, $ctx, $entityType, $step, $edges),
            Definition::STEP_SWITCH => $this->evaluateSwitch($visit, $ctx, $entityType, $step, $edges),
            Definition::STEP_FOREACH => $this->evaluateLoop($visit, $definition, $ctx, $entityType, $step, $edges, $budget),
            default => $this->evaluateStop($visit, $step),
        };

        if ($this->isStale($step, $ctx, $entityType, $evaluation['step']->getStatus())) {
            $evaluation['step']->markStale();
        }

        // Steps reached only because the walk continued past a terminal failure
        // production would have stopped on: flag them, but keep a fresh failure
        // visible (surfacing every problem is the point).
        if ($visit->isPastProductionStop()
            && in_array($evaluation['step']->getStatus(), [TraceStepStatus::WOULD_RUN, TraceStepStatus::SKIPPED], true)
        ) {
            $evaluation['step']->setStatus(TraceStepStatus::PRODUCTION_STOPS_HERE);
            $evaluation['step']->addNote((string) __('A real run would have stopped before this step.'));
        }

        return $evaluation;
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateAction(
        Visit $visit,
        Definition $definition,
        ExecutionContext $ctx,
        string $entityType,
        array $step,
        array $edges
    ): array {
        $code = (string) ($step['action'] ?? '');
        $follow = [['label' => 'next', 'target' => $edges['next'] ?? null]];

        if (!$this->actionPool->has($code)) {
            return [
                'step' => new TraceStep(
                    $visit->getStepKey(),
                    Definition::STEP_ACTION,
                    TraceStepStatus::WOULD_FAIL,
                    ActionPool::describeMissing($code),
                    is_array($step['config'] ?? null) ? $step['config'] : [],
                    null,
                    null,
                    'next',
                    [(string) __('A real run would stop here.')]
                ),
                'edges' => $follow,
                'production_stops' => true,
            ];
        }

        $action = $this->actionPool->get($code);
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        // For the texts of later steps, also when this one can't be simulated yet
        $ctx->setStepOutput($visit->getStepKey(), $this->withPlaceholders($action, [], $config));
        $label = $action instanceof ActionMetadataInterface ? $action->getLabel() : $code;
        try {
            $config = $this->variableResolver->resolveActionConfig($action, $config, $ctx);
        } catch (TextException $e) {
            return $this->failed($visit, $ctx, $step, $config, $this->secretMask->hide($e->getMessage()), $follow);
        }

        if (!$action instanceof SimulateableActionInterface) {
            $output = $this->withPlaceholders($action, [], $config);
            $ctx->setStepOutput($visit->getStepKey(), $output);
            $this->markChanged($action, $ctx);
            return [
                'step' => new TraceStep(
                    $visit->getStepKey(),
                    Definition::STEP_ACTION,
                    TraceStepStatus::WOULD_RUN,
                    (string) __('Would run "%1"', $label),
                    $config,
                    null,
                    null,
                    'next',
                    [(string) __('The test can\'t show what this step does.')],
                    $output
                ),
                'edges' => $follow,
                'production_stops' => false,
            ];
        }

        try {
            $result = $this->simulate($action, $config, $ctx, $entityType);
        } catch (\Throwable $e) {
            return $this->failed($visit, $ctx, $step, $config, $this->secretMask->hide($e->getMessage()), $follow);
        } finally {
            $ctx->setItemEntityId(null);
        }

        $config = ReadableConfig::from($action, $config);
        if ($result->isFailure()) {
            $error = (string) ($result->getError() ?? __('This step didn\'t work, but gave no reason.'));
            return $this->failed($visit, $ctx, $step, $config, $error, $follow);
        }

        $output = $result->getOutput();
        $stepOutput = array_diff_key($output, ['simulated' => true, 'would' => true]);
        if ($result->isSuccess()) {
            $stepOutput = $this->withPlaceholders($action, $stepOutput, $config);
        }
        // Later steps can use it, as in a real run
        $ctx->setStepOutput($visit->getStepKey(), $stepOutput);
        if ($result->isSuccess()) {
            $this->markChanged($action, $ctx);
        }
        $status = $result->isSuccess() ? TraceStepStatus::WOULD_RUN : TraceStepStatus::SKIPPED;
        $would = isset($output['would']) && is_string($output['would'])
            ? $output['would']
            : (string) ($status === TraceStepStatus::SKIPPED && !empty($output['reason'])
                ? __('Would do nothing: %1', $output['reason'])
                : __('Would run "%1"', $label));

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_ACTION,
                $status,
                $would,
                $config,
                null,
                null,
                'next',
                [],
                $stepOutput
            ),
            'edges' => $follow,
            'production_stops' => false,
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $config
     * @param array<int, array{label: string, target: ?string}> $follow
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function failed(
        Visit $visit,
        ExecutionContext $ctx,
        array $step,
        array $config,
        string $error,
        array $follow
    ): array {
        $traceStep = new TraceStep(
            $visit->getStepKey(),
            Definition::STEP_ACTION,
            TraceStepStatus::WOULD_FAIL,
            (string) __('Would fail: %1', $error),
            $config,
            null,
            null,
            'next',
            [$this->failureNote($ctx, $step)]
        );
        return ['step' => $traceStep->setError($error), 'edges' => $follow, 'production_stops' => true];
    }

    private function markChanged(ActionInterface $action, ExecutionContext $ctx): void
    {
        if ($action instanceof ActionMetadataInterface && !$action instanceof ReturnsRecordsInterface) {
            $this->simulatedChanges->markChanged($ctx, $action->getApplicableEntities());
        }
    }

    /**
     * Whether the step looked at a record that an earlier step would have changed. Steps that know what the ones
     * before would do have asked for it.
     *
     * @param array<string, mixed> $step
     */
    private function isStale(array $step, ExecutionContext $ctx, string $entityType, TraceStepStatus $status): bool
    {
        if (($step['type'] ?? null) === Definition::STEP_ACTION) {
            $code = (string) ($step['action'] ?? '');
            $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

            return $status !== TraceStepStatus::WOULD_RUN && $action instanceof ActionMetadataInterface
                && !$this->simulatedChanges->wasAsked($ctx)
                && $this->simulatedChanges->isUnknown($ctx, $action->getApplicableEntities());
        }
        $trees = match ($step['type'] ?? null) {
            Definition::STEP_BRANCH => [$step['conditions_serialized'] ?? null],
            Definition::STEP_SWITCH => array_column((array) ($step['cases'] ?? []), 'conditions_serialized'),
            default => [],
        };
        foreach (($step['revalidate_entity'] ?? true) ? $trees : [] as $serialized) {
            $tree = is_string($serialized) ? json_decode($serialized, true) : null;
            if (is_array($tree) && $tree !== [] && !$this->conditionEvaluator->comparesOnlyValues($tree)) {
                return $this->simulatedChanges->isUnknown($ctx, [$entityType]);
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $config
     * @throws MissingRecordException outside a loop, where the run would fail
     */
    private function simulate(
        SimulateableActionInterface $action,
        array $config,
        ExecutionContext $ctx,
        string $entityType
    ): ActionResultInterface {
        try {
            $this->chooseRecord($action, $ctx, $entityType);
            return $this->secretMask->hideInResult($action->simulate($ctx, $config));
        } catch (MissingRecordException $e) {
            return $ctx->getIteration() === null ? throw $e : ActionResult::skipped($e->getMessage());
        }
    }

    /**
     * Values that only exist after a real run, such as the number of a new
     * invoice, show as their name: "[Invoice number]".
     *
     * @param array<string, mixed> $output
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function withPlaceholders(ActionInterface $action, array $output, array $config): array
    {
        if ($action instanceof DescribesOutputInterface) {
            $fields = $action instanceof ConfiguredOutputInterface
                ? $action->getConfiguredOutputFields($config)
                : $action->getOutputFields();
            foreach ($fields as $name => $label) {
                $output[$name] ??= '[' . $label . ']';
            }
        }
        return $output;
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateDelay(Visit $visit, ExecutionContext $ctx, array $step, array $edges): array
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $timing = $this->computeTiming($visit, $ctx, $config);
        $resumeAt = $this->localTime($timing);
        $would = $timing['clamped']
            ? (string) __('Would wait until %1, the longest wait this shop allows', $resumeAt)
            : (string) __('Would wait until %1', $resumeAt);

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_DELAY,
                TraceStepStatus::WOULD_RUN,
                $would,
                $config,
                null,
                $timing,
                'next'
            ),
            'edges' => [['label' => 'next', 'target' => $edges['next'] ?? null]],
            'production_stops' => false,
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateWait(Visit $visit, ExecutionContext $ctx, array $step, array $edges): array
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $event = (string) ($config['event'] ?? '');
        $label = (string) __($this->triggerRegistry->getByEvent($event)['label'] ?? $event);
        $timing = $this->computeTiming($visit, $ctx, ['duration' => $config['timeout'] ?? 'PT0S']);

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_WAIT,
                TraceStepStatus::WOULD_RUN,
                (string) __('Would wait for "%1" until %2. The test shows both paths.', $label, $this->localTime($timing)),
                $config,
                null,
                $timing,
                null,
                [
                    (string) __('One path runs if it happens in time, the other one if it doesn\'t.'),
                ]
            ),
            'edges' => [
                ['label' => 'on_event', 'target' => $edges['on_event'] ?? null],
                ['label' => 'on_timeout', 'target' => $edges['on_timeout'] ?? null],
            ],
            'production_stops' => false,
        ];
    }

    /**
     * Nobody decides during a test, so it takes all three ways on
     *
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateApproval(Visit $visit, ExecutionContext $ctx, array $step, array $edges): array
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $timing = $this->computeTiming($visit, $ctx, ['duration' => $config['timeout'] ?? 'PT0S']);
        $role = trim((string) ($config['assignee_role'] ?? ''));

        // Nobody has decided, so later steps show the names of these values: "[Approved amount]"
        $payload = [];
        foreach ((array) ($config['payload_fields'] ?? []) as $field) {
            if (is_array($field) && isset($field['key']) && is_string($field['key'])) {
                $payload[$field['key']] = '[' . (($field['label'] ?? '') ?: $field['key']) . ']';
            }
        }
        $output = [
            'resolution' => 'approved',
            'task_uuid' => '[' . __('Approval') . ']',
            'decided_by' => '[' . __('Decided by') . ']',
            'note' => '[' . __('Note about the decision') . ']',
        ];
        if ($payload !== []) {
            $output['payload'] = $payload;
        }
        $ctx->setStepOutput($visit->getStepKey(), $output);

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_APPROVAL,
                TraceStepStatus::WOULD_RUN,
                $role !== ''
                    ? (string) __(
                        'Would ask "%1" for a decision until %2. The test shows all paths.',
                        $role,
                        $this->localTime($timing)
                    )
                    : (string) __(
                        'Would wait for a decision until %1. The test shows all paths.',
                        $this->localTime($timing)
                    ),
                $config,
                null,
                $timing,
                null,
                [
                    (string) __('One path runs after an approval.'),
                    (string) __('One path runs after a rejection.'),
                    (string) __('One path runs if nobody decides in time.'),
                ]
            ),
            'edges' => [
                ['label' => 'on_approved', 'target' => $edges['on_approved'] ?? null],
                ['label' => 'on_rejected', 'target' => $edges['on_rejected'] ?? null],
                ['label' => 'on_timeout', 'target' => $edges['on_timeout'] ?? null],
            ],
            'production_stops' => false,
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateBranch(Visit $visit, ExecutionContext $ctx, string $entityType, array $step, array $edges): array
    {
        $serialized = is_string($step['conditions_serialized'] ?? null) ? (string) $step['conditions_serialized'] : '';
        $revalidate = (bool) ($step['revalidate_entity'] ?? true);

        [$result, $failed, $checks] = $this->evaluateConditionTree($serialized, $entityType, $ctx, $revalidate);

        if ($failed) {
            // Show both edges instead of making one up
            return [
                'step' => new TraceStep(
                    $visit->getStepKey(),
                    Definition::STEP_BRANCH,
                    TraceStepStatus::WOULD_FAIL,
                    (string) __('This can\'t be checked with this record.'),
                    [],
                    ['serialized' => $serialized, 'result' => false, 'revalidated' => $revalidate],
                    null,
                    null,
                    [(string) __('The test shows both paths.')]
                ),
                'edges' => [
                    ['label' => 'on_true', 'target' => $edges['on_true'] ?? null],
                    ['label' => 'on_false', 'target' => $edges['on_false'] ?? null],
                ],
                'production_stops' => false,
            ];
        }

        $edgeTaken = $result ? 'on_true' : 'on_false';
        $condition = $serialized === ''
            ? null
            : ['serialized' => $serialized, 'result' => $result, 'revalidated' => $revalidate];
        $would = $serialized === ''
            ? (string) __('There is no condition, so it always goes on with "Yes".')
            : (string) ($result ? __('Yes, it fits.') : __('No, it doesn\'t fit.'));

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_BRANCH,
                TraceStepStatus::WOULD_RUN,
                $would,
                [],
                $condition,
                null,
                $edgeTaken,
                [],
                ['result' => $result, 'checks' => $checks]
            ),
            'edges' => [['label' => $edgeTaken, 'target' => $edges[$edgeTaken] ?? null]],
            'production_stops' => false,
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateSwitch(Visit $visit, ExecutionContext $ctx, string $entityType, array $step, array $edges): array
    {
        $revalidate = (bool) ($step['revalidate_entity'] ?? true);
        $matched = null;
        $edgeTaken = null;
        $cases = [];

        foreach ((array) ($step['cases'] ?? []) as $case) {
            if (!is_array($case) || !isset($case['key'])) {
                continue;
            }
            $serialized = is_string($case['conditions_serialized'] ?? null) ? (string) $case['conditions_serialized'] : '';
            [$result, $failed, $checks] = $this->evaluateConditionTree($serialized, $entityType, $ctx, $revalidate);
            $cases[] = ['key' => (string) $case['key'], 'result' => $result, 'checks' => $checks];
            if ($failed) {
                // Any unevaluable case: explore every edge, like a wait.
                $follow = [];
                foreach ($step['cases'] as $c) {
                    if (is_array($c) && isset($c['key'])) {
                        $follow[] = ['label' => 'case:' . (string) $c['key'], 'target' => $edges['case:' . (string) $c['key']] ?? null];
                    }
                }
                $follow[] = ['label' => 'default', 'target' => $edges['default'] ?? null];
                return [
                    'step' => new TraceStep(
                        $visit->getStepKey(),
                        Definition::STEP_SWITCH,
                        TraceStepStatus::WOULD_FAIL,
                        (string) __('One of the paths can\'t be checked with this record.'),
                        [],
                        null,
                        null,
                        null,
                        [(string) __('The test shows all paths.')]
                    ),
                    'edges' => $follow,
                    'production_stops' => false,
                ];
            }
            if ($result) {
                $matched = (string) $case['key'];
                $edgeTaken = 'case:' . $matched;
                break;
            }
        }

        if ($matched === null) {
            $edgeTaken = 'default';
            $would = (string) __('No path fits, so it goes on with "Everything else".');
        } else {
            $would = (string) __('Goes on with "%1".', StepNames::getPathName($step, $matched));
        }

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_SWITCH,
                TraceStepStatus::WOULD_RUN,
                $would,
                [],
                null,
                null,
                $edgeTaken,
                [],
                ['matched' => $matched, 'cases' => $cases]
            ),
            'edges' => [['label' => (string) $edgeTaken, 'target' => $edges[(string) $edgeTaken] ?? null]],
            'production_stops' => false,
        ];
    }

    /**
     * The steps of a loop run for real items, as far as they are shown
     *
     * @param array<string, mixed> $step
     * @param array<string, ?string> $edges
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool, item_steps: TraceStep[]}
     */
    private function evaluateLoop(
        Visit $visit,
        Definition $definition,
        ExecutionContext $ctx,
        string $entityType,
        array $step,
        array $edges,
        ?LoopBudget $budget = null
    ): array {
        $list = $this->loopItems->getItems($step, $ctx, $entityType);
        $count = count($list['items']);
        $body = $edges['body'] ?? null;
        $parent = $ctx->getIteration();
        $problem = $list['error'] ?? ($ctx->getParentIteration() !== null
            ? (string) __('Only two levels of loops are allowed. Move this loop out one level.')
            : ($body !== null ? $budget?->reserve($list['total']) : null));
        if ($problem !== null) {
            $trace = new TraceStep($visit->getStepKey(), Definition::STEP_FOREACH, TraceStepStatus::WOULD_FAIL, $problem);
            return ['step' => $trace->setError($problem), 'edges' => [], 'production_stops' => true, 'item_steps' => []];
        }
        $budget ??= new LoopBudget($this->loopItems->limit());
        $notes = array_filter([$list['message']]);
        if ($body !== null && $count > self::LOOP_ITEMS_SHOWN) {
            $notes[] = (string) __('The first %1 items are shown here.', self::LOOP_ITEMS_SHOWN);
        }

        $itemSteps = $errors = [];
        $runEnds = $runFails = false;
        $loopSteps = $definition->getLoopSteps($visit->getStepKey());
        foreach ($body === null ? [] : array_slice($list['items'], 0, self::LOOP_ITEMS_SHOWN) as $index => $item) {
            $ctx->enterItem($index, $item);
            $explorer = new PathExplorer(count($loopSteps));
            $explorer->seed($body, $visit);
            try {
                $steps = $this->explore($explorer, $definition, $ctx, $entityType, $budget)['steps'];
            } finally {
                $ctx->leaveItem($loopSteps);
            }

            foreach ($steps as $itemStep) {
                if ($itemStep->getIteration() === null) {
                    $itemStep->setIteration($index, $parent);
                }
                if ($itemStep->getStatus() === TraceStepStatus::WOULD_FAIL) {
                    $errors[$index] ??= [
                        'item' => $index + 1,
                        'step' => $itemStep->getStepKey(),
                        'error' => (string) $itemStep->getWould(),
                    ];
                }
                $runFails = $runFails || ($itemStep->getStatus() === TraceStepStatus::WOULD_FAIL
                    && ($itemStep->getType() === Definition::STEP_FOREACH
                        || $this->endsRun($definition->getStep($itemStep->getStepKey()))));
                $runEnds = $runEnds || ($itemStep->getType() === Definition::STEP_STOP
                    && $itemStep->getStatus() === TraceStepStatus::WOULD_RUN);
            }
            array_push($itemSteps, ...$steps);
            if ($runEnds || $runFails) {
                break;
            }
        }
        $output = [
            'count' => $count,
            'succeeded' => $count - count($errors),
            'failed' => count($errors),
            'total' => $list['total'],
            'errors' => array_values($errors),
            'message' => $list['message'],
        ];
        $ctx->setStepOutput($visit->getStepKey(), $output);

        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                Definition::STEP_FOREACH,
                TraceStepStatus::WOULD_RUN,
                (string) ($count === 1
                    ? __('Would run the steps inside for %1 item', $count)
                    : __('Would run the steps inside for %1 items', $count)),
                ['list' => (string) ($step['list'] ?? '')],
                null,
                null,
                $runEnds ? null : 'next',
                $notes,
                $output
            ),
            'edges' => $runEnds ? [] : [['label' => 'next', 'target' => $edges['next'] ?? null]],
            'production_stops' => $runFails,
            'item_steps' => $itemSteps,
        ];
    }

    /**
     * @param array<string, mixed> $step
     */
    private function failureNote(ExecutionContext $ctx, array $step): string
    {
        return (string) ($ctx->getIteration() === null || $this->endsRun($step)
            ? __('A real run would stop here.')
            : __('Only this item would stop here.'));
    }

    /**
     * @param array<string, mixed> $step
     */
    private function endsRun(array $step): bool
    {
        $code = (string) ($step['action'] ?? '');
        return $this->actionPool->has($code) && $this->actionPool->get($code) instanceof EndsRunInterface;
    }

    /**
     * @param array<string, mixed> $step
     * @return array{step: TraceStep, edges: array<int, array{label: string, target: ?string}>, production_stops: bool}
     */
    private function evaluateStop(Visit $visit, array $step): array
    {
        return [
            'step' => new TraceStep(
                $visit->getStepKey(),
                (string) ($step['type'] ?? Definition::STEP_STOP),
                TraceStepStatus::WOULD_RUN,
                (string) __('The workflow ends here'),
                [],
                null,
                null,
                null
            ),
            'edges' => [],
            'production_stops' => false,
        ];
    }

    /**
     * Evaluate a serialized condition tree the way production does, but report
     * whether it was unevaluable (malformed tree, or a revalidation that finds
     * no entity) rather than silently collapsing to false.
     *
     * @return array{0: bool, 1: bool, 2: array<int, array<string, mixed>>} [result, failed, what was found]
     */
    private function evaluateConditionTree(string $serialized, string $entityType, ExecutionContext $ctx, bool $revalidate): array
    {
        if (trim($serialized) === '') {
            return [true, false, []];
        }
        if ($revalidate && $ctx->getEntityId() > 0
            && $this->hydrationProvider->getEntity($entityType, $ctx->getEntityId(), false) === null
        ) {
            return [false, true, []];
        }
        try {
            $result = $this->conditionEvaluator->evaluateSerialized($serialized, $entityType, $ctx, $revalidate);
            return [$result, false, $this->conditionEvaluator->getChecks()];
        } catch (\InvalidArgumentException $e) {
            return [false, true, []];
        }
    }

    /**
     * @param array{resume_at: string, timezone: string} $timing
     */
    private function localTime(array $timing): string
    {
        return $this->timezone->formatDateTime(
            new \DateTime($timing['resume_at'], new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT,
            null,
            $timing['timezone']
        );
    }

    /**
     * Resolve a delay/wait resume time via the shared DelayCalculator — the
     * same store timezone and ceiling clamp production uses. Dry-run only
     * annotates it; it never parks. Several waits on a path add up.
     *
     * @param array<string, mixed> $config
     * @return array{resume_at: string, clamped: bool, timezone: string}
     */
    private function computeTiming(Visit $visit, ExecutionContext $ctx, array $config): array
    {
        $maxDays = (int) $this->scopeConfig->getValue(Executor::CONFIG_MAX_DELAY_DAYS);
        if ($maxDays <= 0) {
            $maxDays = Executor::DEFAULT_MAX_DELAY_DAYS;
        }
        $timezone = (string) $this->scopeConfig->getValue(
            'general/locale/timezone',
            ScopeInterface::SCOPE_STORE,
            (string) $ctx->getStoreId()
        );
        if ($timezone === '') {
            $timezone = 'UTC';
        }

        $now = $visit->getTime();
        try {
            [$resume, $clamped] = $this->delayCalculator->computeResumeAt($now, $config, $timezone, $maxDays);
        } catch (\InvalidArgumentException $e) {
            $resume = $now;
            $clamped = false;
        }

        return [
            'resume_at' => $resume->format('Y-m-d H:i:s'),
            'clamped' => $clamped,
            'timezone' => $timezone,
        ];
    }
}
