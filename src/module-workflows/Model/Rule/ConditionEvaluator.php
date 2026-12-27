<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Relation\RelationContext;

/**
 * Orchestrates two-phase condition evaluation (docs/06-conditions.md).
 *
 * The condition tree (salesrule-style serialized JSON) is loaded into a
 * WorkflowRule whose root combine is resolved per entity type. The validated
 * model is a DataObject that carries, besides the entity data, the hydration
 * convention keys defined on HydrationProviderInterface:
 *
 *   __hydration_provider  HydrationProviderInterface instance
 *   __entity_type         execution entity type (e.g. sales_order)
 *   __entity_id           execution entity id ($ctx->getEntityId())
 *   __hydration_fresh     bool — bypass identity map on hydration
 *
 * Every condition/combine in the tree reaches phase-2 hydration through
 * these keys; cross-entity combines propagate them with adjusted
 * coordinates. This convention is the single wiring point between the
 * evaluator and the condition classes — keep them in sync.
 *
 * Phase 1 (evaluate / revalidate=false): the model wraps the frozen trigger
 * snapshot; hydration only happens lazily on attribute miss.
 * Post-delay revalidation (evaluateSerialized with $revalidateEntity=true):
 * the entity is re-hydrated FRESH and validated instead of the snapshot; a
 * vanished entity fails closed (false).
 */
class ConditionEvaluator
{
    public function __construct(
        private readonly WorkflowRuleFactory $workflowRuleFactory,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly RelationContext $relationContext,
        private readonly ConditionTypeResolver $typeResolver
    ) {
    }

    /**
     * Evaluate the workflow's root condition tree against the execution.
     * Empty/null conditions mean "always run" => true.
     *
     * @throws \InvalidArgumentException when a condition is malformed or can't be loaded
     */
    public function evaluate(WorkflowInterface $workflow, ExecutionContext $ctx): bool
    {
        return $this->doEvaluate(
            (string)($workflow->getConditionsSerialized() ?? ''),
            $workflow->getEntityType(),
            $ctx,
            false
        );
    }

    /**
     * Evaluate an arbitrary serialized condition tree (branch steps,
     * post-delay gates). $revalidateEntity=true re-hydrates the entity fresh
     * and validates against present-time state instead of the snapshot.
     */
    public function evaluateSerialized(
        string $conditionsSerialized,
        string $entityType,
        ExecutionContext $ctx,
        bool $revalidateEntity
    ): bool {
        return $this->doEvaluate($conditionsSerialized, $entityType, $ctx, $revalidateEntity);
    }

    private function doEvaluate(string $serialized, string $entityType, ExecutionContext $ctx, bool $fresh): bool
    {
        $tree = $this->decode($serialized);
        if ($tree === []) {
            return true;
        }

        // Magento skips conditions it can't load, and a tree without
        // conditions matches everything. Refuse to guess.
        $tree = $this->typeResolver->normalizeTree($tree);
        $unknown = $this->typeResolver->findUnknownTypes($tree);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Workflow conditions can\'t be checked, these are not available: %s',
                implode(', ', $unknown)
            ));
        }

        // Fresh per-tree relation resolution: clears any memo carried over from
        // a prior evaluation in the same (long-lived consumer) process. The
        // RelatedEntity combines thread the fresh flag onto the context
        // themselves from the model, so within this one tree a relation
        // referenced by several conditions still costs a single lookup.
        $this->relationContext->reset();

        $rule = $this->workflowRuleFactory->create();
        $rule->setEntityType($entityType);
        $rule->getConditions()->loadArray($tree);

        $model = $this->buildModel($entityType, $ctx, $fresh);
        if ($model === null) {
            // revalidate_entity=true and the entity no longer exists: fail closed
            return false;
        }

        return (bool)$rule->getConditions()->validate($model);
    }

    private function buildModel(string $entityType, ExecutionContext $ctx, bool $fresh): ?DataObject
    {
        if ($fresh) {
            $model = $this->hydrationProvider->getEntity($entityType, $ctx->getEntityId(), true);
            if ($model === null) {
                return null;
            }
        } else {
            $model = $this->dataObjectFactory->create(['data' => $ctx->getTrigger()]);
        }
        $model->setData(HydrationProviderInterface::KEY_PROVIDER, $this->hydrationProvider);
        $model->setData(HydrationProviderInterface::KEY_ENTITY_TYPE, $entityType);
        $model->setData(HydrationProviderInterface::KEY_ENTITY_ID, $ctx->getEntityId());
        $model->setData(HydrationProviderInterface::KEY_FRESH, $fresh);
        return $model;
    }

    /**
     * @throws \InvalidArgumentException when the serialized tree is malformed
     *         (fail explicitly rather than silently running/skipping actions)
     */
    private function decode(string $serialized): array
    {
        if (trim($serialized) === '') {
            return [];
        }
        try {
            $tree = json_decode($serialized, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(
                'Workflow conditions are not valid JSON: ' . $e->getMessage(),
                0,
                $e
            );
        }
        if ($tree === null || $tree === []) {
            return [];
        }
        if (!is_array($tree)) {
            throw new \InvalidArgumentException('Workflow conditions must decode to a condition-tree array');
        }
        return $tree;
    }
}
