<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedEntityCombine;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * Base combine for workflow condition trees.
 *
 * Differences from the core rule combine:
 *  - validate() accepts any DataObject — trigger snapshots are wrapped
 *    payload arrays, not ORM models (parameter widening, PHP 7.4+);
 *  - short-circuit ordering (docs/06-conditions.md): leaf conditions whose
 *    attribute is already present on the validated model run first, so under
 *    ALL an early false — the common case — never triggers a hydration.
 */
abstract class AbstractWorkflowCombine extends Combine
{
    private ?DataObject $checkedModel = null;

    private ?bool $checkResult = null;

    /**
     * The record the conditions of this group were checked against
     */
    public function getCheckedModel(): ?DataObject
    {
        return $this->checkedModel;
    }

    /**
     * How to call this group in a report, or null when it only groups conditions
     */
    public function getCheckLabel(): ?string
    {
        return null;
    }

    public function wasChecked(): bool
    {
        return $this->checkedModel !== null || $this->checkResult !== null;
    }

    public function getCheckResult(): ?bool
    {
        return $this->checkResult;
    }

    protected function setCheckResult(bool $result): bool
    {
        return $this->checkResult = $result;
    }

    /**
     * "Compare a value" works for every record type, so it is offered everywhere
     *
     * @return array<int, array<string, mixed>>
     */
    public function getNewChildSelectOptions()
    {
        return array_merge(
            parent::getNewChildSelectOptions(),
            [['value' => CompareValue::class, 'label' => __('Any other value')]]
        );
    }

    /**
     * @param DataObject $model
     */
    public function validate(DataObject $model): bool
    {
        return $this->setCheckResult($this->validateModel($model));
    }

    /**
     * Core Combine::validate() semantics (aggregator all/any against the
     * expected TRUE/FALSE value) with snapshot-first child ordering
     */
    protected function validateModel(DataObject $model): bool
    {
        $this->checkedModel = $model;
        $conditions = $this->getFilledConditions();
        if ($conditions === []) {
            return true;
        }
        $all = $this->getAggregator() === 'all';
        $expected = $this->getValue() === null ? true : (bool)$this->getValue();
        foreach ($this->sortForShortCircuit($conditions, $model) as $condition) {
            $validated = (bool)$condition->validate($model);
            if ($all && $validated !== $expected) {
                return false;
            }
            if (!$all && $validated === $expected) {
                return true;
            }
        }
        return $all;
    }

    /**
     * The conditions of this group. A group nobody has put anything into doesn't count:
     * it would match everything.
     *
     * @return array<int, AbstractWorkflowCondition|AbstractWorkflowCombine>
     */
    protected function getFilledConditions(): array
    {
        /** @var array<int, AbstractWorkflowCondition|AbstractWorkflowCombine> $conditions */
        $conditions = (array) $this->getConditions();

        return array_values(array_filter(
            $conditions,
            static fn (mixed $condition): bool => !$condition instanceof self
                || $condition->getCheckLabel() !== null
                || $condition->getFilledConditions() !== []
        ));
    }

    /**
     * Stable partition: in-snapshot leaves first, hydration-requiring leaves
     * and nested combines (which may traverse/hydrate) last
     *
     * @param array<int, AbstractWorkflowCondition|AbstractWorkflowCombine> $conditions
     * @return array<int, AbstractWorkflowCondition|AbstractWorkflowCombine>
     */
    private function sortForShortCircuit(array $conditions, DataObject $model): array
    {
        $inSnapshot = [];
        $deferred = [];
        foreach ($conditions as $condition) {
            $attribute = $condition instanceof Combine ? null : $condition->getAttribute();
            if (is_string($attribute) && $attribute !== '' && $model->hasData($attribute)) {
                $inSnapshot[] = $condition;
            } else {
                $deferred[] = $condition;
            }
        }
        return array_merge($inSnapshot, $deferred);
    }

    /**
     * The entry "Related Entity", if there is a relation from this kind of record
     *
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    protected function relatedEntityChildOptions(RelationPool $relationPool, string $sourceEntityType): array
    {
        if ($relationPool->getBySourceEntityType($sourceEntityType) === []) {
            return [];
        }
        return [
            ['value' => RelatedEntityCombine::class, 'label' => __('Related record')],
        ];
    }

    protected function getHydrationProvider(DataObject $model): ?HydrationProviderInterface
    {
        $provider = $model->getData(HydrationProviderInterface::KEY_PROVIDER);
        return $provider instanceof HydrationProviderInterface ? $provider : null;
    }

    /**
     * Hydrate the entity the validated model itself represents (its
     * convention keys), e.g. the order behind an order snapshot
     */
    protected function hydrateContextEntity(DataObject $model): ?DataObject
    {
        $provider = $this->getHydrationProvider($model);
        $entityType = (string)($model->getData(HydrationProviderInterface::KEY_ENTITY_TYPE) ?? '');
        $entityId = (int)($model->getData(HydrationProviderInterface::KEY_ENTITY_ID) ?? 0);
        if ($provider === null || $entityType === '' || $entityId <= 0) {
            return null;
        }
        $entity = $provider->getEntity(
            $entityType,
            $entityId,
            (bool)$model->getData(HydrationProviderInterface::KEY_FRESH)
        );
        if ($entity !== null) {
            $this->propagateHydrationKeys($model, $entity, $entityType, $entityId);
        }
        return $entity;
    }

    /**
     * Carry the hydration convention onto a derived model (hydrated related
     * entity, wrapped order item, ...) with adjusted entity coordinates
     */
    protected function propagateHydrationKeys(
        DataObject $from,
        DataObject $to,
        string $entityType,
        int $entityId
    ): void {
        $to->setData(HydrationProviderInterface::KEY_PROVIDER, $from->getData(HydrationProviderInterface::KEY_PROVIDER));
        $to->setData(HydrationProviderInterface::KEY_ENTITY_TYPE, $entityType);
        $to->setData(HydrationProviderInterface::KEY_ENTITY_ID, $entityId);
        $to->setData(HydrationProviderInterface::KEY_FRESH, (bool)$from->getData(HydrationProviderInterface::KEY_FRESH));
        $to->setData(HydrationProviderInterface::KEY_CONTEXT, $from->getData(HydrationProviderInterface::KEY_CONTEXT));
    }
}
