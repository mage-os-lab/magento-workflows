<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\WebsiteScope;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\Variable\VariableCatalog;

/**
 * Tests a workflow with a real record: what would it do right now? Nothing is
 * changed, sent or stored, and secrets are only shown by name.
 *
 * The definition is checked first, a broken one is not tested. The person's
 * permissions for single actions are not part of that check: whoever may test may
 * also see what a step would do that they couldn't add.
 */
class DryRunService
{
    public const MAX_DISTINCT_STEPS = PathExplorer::DEFAULT_MAX_DISTINCT_STEPS;

    /** Seconds until a test opens without a record that fits */
    private const PATIENCE = 1.0;

    public function __construct(
        private readonly WorkflowValidator $validator,
        private readonly ConditionEvaluator $conditionEvaluator,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly Walker $walker,
        private readonly SimulationContextFactory $contextFactory,
        private readonly FanOutTracePreview $fanOutTracePreview,
        private readonly VariableCatalog $variableCatalog,
        private readonly RecordAccess $recordAccess,
        private readonly WebsiteScope $websiteScope,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly TriggerRecordsPool $triggerRecords,
        private readonly SimulatedChanges $simulatedChanges
    ) {
    }

    /**
     * @throws AuthorizationException when the user may not see records of this type
     */
    public function run(DryRunRequest $request): Trace
    {
        $this->recordAccess->assertAllowed($request->getEntityType());
        $header = $this->header($request);
        try {
            $this->assertMayTest($request);
        } catch (AuthorizationException $e) {
            return new Trace($header['workflow'], $header['entity'], [
                ValidationMessage::error('DRY_RUN_STORED_KEY', $e->getMessage()),
            ]);
        }

        // 1. validation pipeline, dry-run subset. A broken graph short-circuits with the
        //    findings and no trace.
        $result = $this->validator->validate(
            new ValidationSubject($request->getDefinitionJson(), $request->getConditionsSerialized()),
            new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT, ValidationContext::KIND_STANDARD, true)
        );
        if ($result->hasErrors()) {
            return new Trace($header['workflow'], $header['entity'], $result->getMessages());
        }

        $definition = Definition::fromJson($request->getDefinitionJson());

        // Fan-out preview: resolve the relation live against the subject
        // (as the fan-out source) and report "would dispatch N (first 3: …)".
        // Purely additive — null for non-fan-out workflows.
        $fanOutNode = $this->fanOutTracePreview->build($request->getFanOut(), $request->getEntityId());

        // 2. Missing entity is a trace-level error up front (real-entity runs
        //    only). Production has no execution-level skipped-on-missing-entity
        //    path — a vanished entity surfaces per-action there (issue #13) —
        //    but a dry run against a nonexistent entity is operator error and
        //    deserves an immediate, explicit answer.
        if (!$request->isSynthetic()
            && $request->getEntityId() !== null && $request->getEntityId() > 0
            && $this->hydrationProvider->getEntity($request->getEntityType(), $request->getEntityId(), false) === null
        ) {
            return new Trace($header['workflow'], $header['entity'], [
                ValidationMessage::error(
                    'DRY_RUN_ENTITY_NOT_FOUND',
                    (string) __('There is no record with the ID %1.', (int) $request->getEntityId())
                ),
            ]);
        }

        $ctx = $this->buildContext($request);
        if (!$this->websiteScope->contains($request->getWebsiteIds(), $ctx->getStoreId())) {
            return new Trace($header['workflow'], $header['entity'], [
                ValidationMessage::error(
                    'DRY_RUN_OTHER_WEBSITE',
                    (string) __('This workflow doesn\'t run for the website of this record.')
                ),
            ]);
        }

        $obstacle = $request->isSynthetic() || $request->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            ? null
            : $this->triggerRecords->getObstacle($request->getTriggerRef(), (int) $request->getEntityId());

        // 3. Root condition gate: an entity the workflow would not fire on
        //    yields an empty, flagged trace — honest about the skip.
        $matches = $this->rootConditionsMatch($request, $ctx);
        $checks = $this->conditionEvaluator->getChecks();
        $entryKey = $matches ? $definition->getEntryKey() : null;
        $walk = $entryKey === null ? ['steps' => [], 'truncated' => false] : $this->walker->walk(
            $definition,
            $ctx,
            $request->getEntityType(),
            $entryKey,
            self::MAX_DISTINCT_STEPS
        );

        return new Trace(
            $header['workflow'],
            $header['entity'],
            [],
            $walk['steps'],
            !$matches,
            $walk['truncated'],
            $fanOutNode,
            $checks,
            $obstacle
        );
    }

    /**
     * The newest records for a test. The first of them that the workflow runs for comes first, so the test shows
     * something.
     *
     * @return array<int, array{id: int, label: string, hint: string|null, payload: array<string, mixed>|null}>
     * @throws AuthorizationException when the user may not see records of this type
     */
    public function getRecords(DryRunRequest $request): array
    {
        $this->recordAccess->assertAllowed($request->getEntityType());
        $isEvent = $request->getTriggerType() === WorkflowInterface::TRIGGER_TYPE_EVENT;
        $event = $isEvent ? $request->getTriggerRef() : '';
        $records = $this->triggerRecords->search($request->getEntityType(), $event, '');
        try {
            $this->assertMayTest($request);
        } catch (AuthorizationException) {
            return $records;
        }
        $end = microtime(true) + self::PATIENCE;
        foreach ($records as $i => $record) {
            if ($this->isFor($request->withEntity($record['id'], $record['payload'] ?? []))) {
                unset($records[$i]);
                return [$record, ...$records];
            }
            if (microtime(true) > $end) {
                break;
            }
        }
        return $records;
    }

    private function isFor(DryRunRequest $request): bool
    {
        $ctx = $this->buildContext($request);

        return $this->websiteScope->contains($request->getWebsiteIds(), $ctx->getStoreId())
            && $this->rootConditionsMatch($request, $ctx);
    }

    /**
     * @throws AuthorizationException when the workflow uses stored keys the user may not use
     */
    private function assertMayTest(DryRunRequest $request): void
    {
        $this->lifecycle->assertMayTest([
            'trigger_type' => $request->getTriggerType(),
            'trigger_ref' => $request->getTriggerRef(),
            'entity_type' => $request->getEntityType(),
            'conditions_serialized' => $request->getConditionsSerialized(),
            'definition' => $request->getDefinitionJson(),
        ], (int) $request->getWorkflowId());
    }

    /**
     * What a step knows when a run gets there. Whether it would get there with this record doesn't matter.
     *
     * @throws AuthorizationException when the user may not see records of this type
     */
    public function getContextAt(DryRunRequest $request, string $stepKey): ExecutionContext
    {
        $this->recordAccess->assertAllowed($request->getEntityType());
        $ctx = $this->buildContext($request);
        $this->walker->walkTo(
            $stepKey,
            Definition::fromJson($request->getDefinitionJson()),
            $ctx,
            $request->getEntityType()
        );
        return $ctx;
    }

    private function rootConditionsMatch(DryRunRequest $request, ExecutionContext $ctx): bool
    {
        $serialized = (string) ($request->getConditionsSerialized() ?? '');
        if (trim($serialized) === '') {
            return true;
        }
        try {
            return $this->conditionEvaluator->evaluateSerialized(
                $serialized,
                $request->getEntityType(),
                $ctx,
                false
            );
        } catch (\InvalidArgumentException $e) {
            // The validator reports broken conditions before a run gets here.
            // A real run would fail, so don't show steps it never reaches.
            return false;
        }
    }

    private function buildContext(DryRunRequest $request): ExecutionContext
    {
        $overrides = $request->getOverrides();
        if (!$this->recordAccess->isAllowed('customer')) {
            unset($overrides['customer_id']); // steps would show who that is
        }
        $trigger = $request->isSynthetic()
            ? (array) $request->getTriggerPayload()
            : $this->variableCatalog->getSamplePayload(
                $request->getTriggerType(),
                $request->getTriggerRef(),
                $request->getEntityType(),
                (int) ($request->getEntityId() ?? 0),
                array_intersect_key($overrides, ['customer_id' => true])
            );
        $trigger = $this->override($trigger, $overrides);

        $entityId = (int) ($trigger['entity_id'] ?? $request->getEntityId() ?? 0);
        $storeId = (int) ($trigger['store_id'] ?? 0);

        $ctx = $this->contextFactory->create(
            (int) ($request->getWorkflowId() ?? 0),
            $request->getEntityType(),
            $entityId,
            $storeId,
            $trigger,
            $request->getWorkflowName()
        );
        $ctx->setPreviewWebsites($request->getWebsiteIds());
        // Steps load the record again. A total of 500 to test with stays 500 for them.
        $this->simulatedChanges->startWith(
            $ctx,
            $request->getEntityType(),
            $entityId,
            array_filter($request->isSynthetic() ? $trigger : $overrides, 'is_scalar')
        );
        return $ctx;
    }

    /**
     * Lists are replaced as a whole. Otherwise an order couldn't be tested with fewer items.
     *
     * @param array<string|int, mixed> $values
     * @param array<string|int, mixed> $overrides
     * @return array<string|int, mixed>
     */
    private function override(array $values, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $values[$key] = is_array($value) && !array_is_list($value) && is_array($values[$key] ?? null)
                ? $this->override($values[$key], $value)
                : $value;
        }
        return $values;
    }

    /**
     * @return array{workflow: array{id?: int, name?: string}, entity: array{type: string, id?: ?int}}
     */
    private function header(DryRunRequest $request): array
    {
        $workflow = ['name' => $request->getWorkflowName()];
        if ($request->getWorkflowId() !== null) {
            $workflow['id'] = (int) $request->getWorkflowId();
        }
        return [
            'workflow' => $workflow,
            'entity' => ['type' => $request->getEntityType(), 'id' => $request->getEntityId()],
        ];
    }
}
