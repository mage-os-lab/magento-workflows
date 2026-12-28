<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Relation\RelationContext;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\ValueNames;
use MageOS\Workflows\Model\Variable\ValueReader;
use MageOS\Workflows\Model\Variable\VariableResolver;

/**
 * Checks conditions (docs/06-conditions.md): first with the data of the event, and only loads the
 * record when that lacks a field.
 *
 * The conditions find what they need for loading in the data that is checked, in the keys of
 * HydrationProviderInterface. Conditions about another record pass them on with its type and ID.
 *
 * With $revalidateEntity the record is always loaded. If it is gone, the conditions don't match.
 */
class ConditionEvaluator
{
    /**
     * Conditions of the last evaluation, with what they found
     */
    private ?object $lastConditions = null;
    private ?ValueReader $lastReader = null;

    public function __construct(
        private readonly WorkflowRuleFactory $workflowRuleFactory,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly RelationContext $relationContext,
        private readonly ConditionTypeResolver $typeResolver,
        private readonly VariableResolver $variableResolver,
        private readonly ValueNames $valueNames,
        private readonly SimulatedChanges $simulatedChanges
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
        return $this->evaluateSerialized(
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
        $this->lastConditions = null;
        $tree = $this->decode($conditionsSerialized);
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

        $tree = $this->fillValues($tree, $entityType, $ctx);

        // Fresh per-tree relation resolution: clears any memo carried over from
        // a prior evaluation in the same (long-lived consumer) process. The
        // RelatedEntity combines thread the fresh flag onto the context
        // themselves from the model, so within this one tree a relation
        // referenced by several conditions still costs a single lookup.
        $this->relationContext->reset();

        $rule = $this->workflowRuleFactory->create();
        $rule->setEntityType($entityType);
        /** @var AbstractWorkflowCombine $conditions */
        $conditions = $rule->getConditions();
        // The root is always a group: Magento ignores a single condition in its place, so everything would match
        $isGroup = array_key_exists('conditions', $tree) || is_subclass_of((string) ($tree['type'] ?? ''), Combine::class);
        $conditions->loadArray($isGroup ? $tree : [
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [$tree],
        ]);

        $model = $this->buildModel($entityType, $ctx, $revalidateEntity && !$this->comparesOnlyValues($tree));
        if ($model === null) {
            // revalidate_entity=true and the entity no longer exists: fail closed
            return false;
        }

        $this->lastConditions = $conditions;
        $this->lastReader = $this->variableResolver->createReader($ctx);

        return (bool)$conditions->validate($model)
            && !Operators::isUnfinishedExclusion($tree)
            && !($this->lastConditions instanceof Combine && $this->hasWrongValue($this->lastConditions));
    }

    /**
     * "None of these applies" would turn a condition that can't match into one that always does
     */
    private function hasWrongValue(Combine $conditions): bool
    {
        foreach ((array) $conditions->getConditions() as $condition) {
            if ($condition instanceof Combine ? $this->hasWrongValue($condition)
                : $condition instanceof AbstractWorkflowCondition && $condition->hasWrongValue()
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the conditions of the last evaluation found, see ConditionReport
     *
     * @param bool $checkAll also check the conditions that no longer mattered, because an earlier one decided
     * @return array<int, array{path: string, label: string, operator: string, expected: string, actual: ?string,
     *     matched: bool, checked: bool}>
     */
    public function getChecks(bool $checkAll = true): array
    {
        return $this->lastConditions instanceof Combine
            ? ConditionReport::fromTree($this->lastConditions, '', $checkAll, $this->lastReader)
            : [];
    }

    /**
     * Conditions on a field of the record can compare it with another value:
     * "Amount paid is at least {{ trigger.grand_total }}". "Compare a value" does it itself.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     * @throws TextException when a value can't be read
     */
    private function fillValues(array $node, string $entityType, ExecutionContext $ctx): array
    {
        if (isset($node['conditions'])) {
            foreach ((array) $node['conditions'] as $index => $child) {
                $node['conditions'][$index] = is_array($child) ? $this->fillValues($child, $entityType, $ctx) : $child;
            }
            return $node;
        }
        $isPath = is_a((string) ($node['type'] ?? ''), TriggerData::class, true);
        if ($isPath && is_string($node['attribute'] ?? null)) {
            $isVariable = ltrim((string) $node['type'], '\\') !== TriggerData::class;
            $node[AbstractWorkflowCondition::KEY_FIELD_NAME] = $this->valueNames->get(
                ($isVariable ? '' : 'trigger.') . $node['attribute'],
                $entityType
            );
        }
        $value = $node['value'] ?? null;
        if (!is_string($value) || !str_contains($value, '{{')) {
            return $node;
        }
        if (($node['type'] ?? null) !== CompareValue::class) {
            // The report shows what a condition was compared with
            $node['value'] = Parser::usesSecrets($value) ? '' : $this->variableResolver->resolve($value, $ctx);
        }
        if (preg_match('/^\s*\{\{\s*([\w.\-]+)\s*(\|[^{}]*)?\}\}\s*$/', $value, $match)) {
            $node[AbstractWorkflowCondition::KEY_VALUE_NAME] = $this->valueNames->get($match[1], $entityType);
        }
        return $node;
    }

    /**
     * Such a tree never looks at the entity. Loading it again for every item
     * of a loop would be wasted.
     *
     * @param array<string, mixed> $node
     */
    public function comparesOnlyValues(array $node): bool
    {
        if (!array_key_exists('conditions', $node)) {
            return ($node['type'] ?? null) === CompareValue::class;
        }
        $children = (array) $node['conditions'];
        foreach ($children as $child) {
            if (!is_array($child) || !$this->comparesOnlyValues($child)) {
                return false;
            }
        }
        return $children !== [];
    }

    private function buildModel(string $entityType, ExecutionContext $ctx, bool $fresh): ?DataObject
    {
        // Without a record there is nothing to load again: a schedule or a digest has none
        $fresh = $fresh
            && $ctx->getEntityId() > 0
            && $entityType !== WorkflowInterface::ENTITY_TYPE_NONE
            && empty($ctx->getTrigger()[TriggerPayload::KEY_DELETED]);
        if ($fresh) {
            $model = $this->hydrationProvider->getEntity($entityType, $ctx->getEntityId(), true);
            if ($model === null) {
                return null;
            }
            // In a test, what the steps before would have changed
            $changed = $this->simulatedChanges->getFields($ctx, $entityType, $ctx->getEntityId());
            if ($changed !== []) {
                $model = (clone $model)->addData($changed);
            }
        } else {
            $model = $this->dataObjectFactory->create(['data' => $ctx->getTrigger()]);
        }
        $model->setData(HydrationProviderInterface::KEY_PROVIDER, $this->hydrationProvider);
        $model->setData(HydrationProviderInterface::KEY_ENTITY_TYPE, $entityType);
        $model->setData(HydrationProviderInterface::KEY_ENTITY_ID, $ctx->getEntityId());
        $model->setData(HydrationProviderInterface::KEY_FRESH, $fresh);
        $model->setData(HydrationProviderInterface::KEY_CONTEXT, $ctx);
        return $model;
    }

    /**
     * @return array<string, mixed>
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
