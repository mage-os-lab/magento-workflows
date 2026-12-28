<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition\RelatedEntity;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Relation\RelationContext;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use Psr\Log\LoggerInterface;

/**
 * A condition about records that belong to this one: the merchant chooses a relation, if
 * there has to be such a record or not, and what applies to it.
 *
 * For relations that can have several records:
 *  - ANY: at least one of them matches
 *  - ALL: every one matches, and there is at least one
 *  - NONE: none matches, or there are none
 *
 * RelationContext limits how many are looked at. ANY and NONE then only count for those.
 * ALL can't be known in that case, so it doesn't match, with a warning in the log.
 *
 * "There is none" can't have conditions of its own, see RelationConditionsCheck.
 */
class Combine extends AbstractWorkflowCombine
{
    public const MATCH_ANY = 'any';
    public const MATCH_ALL = 'all';
    public const MATCH_NONE = 'none';

    public const EXISTS = 1;
    public const NOT_EXISTS = 0;

    /**
     * @param array<string, \Magento\Rule\Model\Condition\AbstractCondition> $targetChildConditions
     *        target entity type => the target's Attribute leaf condition,
     *        offered as child options once a relation of that target is chosen
     *        (di.xml-registered; third-party relation packs append their own)
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly RelationContext $relationContext,
        private readonly RelationPool $relationPool,
        private readonly LoggerInterface $logger,
        private readonly RecordAccess $recordAccess,
        private readonly array $targetChildConditions = [],
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    public function getRelation(): string
    {
        return trim((string) $this->getData('relation'));
    }

    /**
     * What kind of records its conditions look at, null for a relation nobody knows
     */
    public function getRelatedType(): ?string
    {
        return $this->relationPool->has($this->getRelation())
            ? $this->relationPool->get($this->getRelation())->getTargetEntityType()
            : null;
    }

    public function getMatchMode(): string
    {
        $mode = (string) $this->getData('match_mode');
        return in_array($mode, [self::MATCH_ANY, self::MATCH_ALL, self::MATCH_NONE], true)
            ? $mode
            : self::MATCH_ANY;
    }

    /**
     * @return $this
     */
    public function loadValueOptions()
    {
        $this->setValueOption([self::EXISTS => __('Exists'), self::NOT_EXISTS => __('Doesn’t exist')]);
        return $this;
    }

    /**
     * @return string
     */
    public function getValueElementType()
    {
        return 'select';
    }

    /**
     * Persist the two combine-specific keys alongside the core combine shape
     *
     * @param array<string, mixed> $arrAttributes
     * @return array<string, mixed>
     */
    public function asArray(array $arrAttributes = [])
    {
        $out = parent::asArray($arrAttributes);
        $out['relation'] = $this->getRelation();
        $out['match_mode'] = $this->getMatchMode();
        return $out;
    }

    /**
     * @param array<string, mixed> $arr
     * @param string $key
     * @return $this
     */
    public function loadArray($arr, $key = 'conditions')
    {
        $this->setData('relation', $arr['relation'] ?? '');
        $this->setData('match_mode', $arr['match_mode'] ?? self::MATCH_ANY);
        return parent::loadArray($arr, $key);
    }

    /**
     * Child options are the chosen relation's target-entity leaves. Before a
     * relation is picked (or for an unknown code) every registered target's
     * options are offered; once picked, they narrow to that target.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getNewChildSelectOptions()
    {
        $targets = $this->targetChildConditions;
        $relationCode = $this->getRelation();
        if ($relationCode !== '' && $this->relationPool->has($relationCode)) {
            $targetType = $this->relationPool->get($relationCode)->getTargetEntityType();
            if (isset($targets[$targetType])) {
                $targets = [$targetType => $targets[$targetType]];
            }
        }

        $groups = [
            ['value' => self::class, 'label' => __('Group of conditions')],
        ];
        foreach ($targets as $targetType => $condition) {
            $attributeOptions = [];
            foreach ($condition->loadAttributeOptions()->getAttributeOption() as $code => $label) {
                $attributeOptions[] = ['value' => get_class($condition) . '|' . $code, 'label' => $label];
            }
            if ($attributeOptions !== []) {
                // Without a relation every target's attributes are offered, and
                // "Created At" exists on customers and orders
                $groups[] = [
                    'label' => count($targets) === 1 ? __('Related record') : __('Related record (%1)', (string) $targetType),
                    'value' => $attributeOptions,
                ];
            }
        }

        return array_merge_recursive(parent::getNewChildSelectOptions(), $groups);
    }

    /**
     * EXISTS/NOT EXISTS against the resolved relation, qualified by children.
     *
     * @param DataObject $model the source (trigger) entity being evaluated
     * @throws AuthorizationException when somebody tests this and may not see the related records
     */
    public function validate(DataObject $model): bool
    {
        $relationCode = $this->getRelation();
        if ($relationCode === '') {
            // Misconfigured node: fail toward false rather than throw.
            $this->logger->warning('RelatedEntity condition has no relation code; evaluating false');
            return false;
        }
        if ($this->relationPool->has($relationCode)) {
            $this->recordAccess->assertAllowed($this->relationPool->get($relationCode)->getTargetEntityType());
        }

        $expectedExists = $this->getValue() === null ? true : (bool) $this->getValue();
        $this->relationContext->setFresh((bool) $model->getData(HydrationProviderInterface::KEY_FRESH));
        $ids = $this->relationContext->resolve($relationCode, $model);

        if ($this->getFilledConditions() === []) {
            // Bare existence check — the flagship guest case lives here.
            return $this->setCheckResult(($ids !== []) === $expectedExists);
        }

        return $this->setCheckResult($this->qualifiedMatch($model, $relationCode, $ids) === $expectedExists);
    }

    public function getCheckLabel(): ?string
    {
        $code = $this->getRelation();

        return $this->relationPool->has($code) ? (string) $this->relationPool->get($code)->getLabel() : $code;
    }

    /**
     * Resolve each target entity and reduce its per-entity child match by the
     * configured match mode.
     *
     * @param int[] $ids
     */
    private function qualifiedMatch(DataObject $model, string $relationCode, array $ids): bool
    {
        $mode = $this->getMatchMode();
        if ($ids === []) {
            // "all of none" / "any of none" is false; "none of none" is true.
            return $mode === self::MATCH_NONE;
        }

        $provider = $this->getHydrationProvider($model);
        if ($provider === null) {
            return false;
        }

        if ($mode === self::MATCH_ALL && count($ids) >= $this->relationContext->getCap()) {
            // Truncated to-many set: an ALL claim over it is unknowable.
            $this->logger->warning(sprintf(
                'RelatedEntity relation "%s" hit the resolution cap; ALL match is '
                . 'indeterminable and evaluates false',
                $relationCode
            ));
            return false;
        }

        $targetType = $this->relationPool->get($relationCode)->getTargetEntityType();
        $anyMatched = false;
        $allMatched = true;
        $evaluated = 0;
        foreach ($ids as $id) {
            $entity = $provider->getEntity($targetType, (int) $id, $this->relationContext->isFresh());
            if ($entity === null) {
                $allMatched = false;
                continue;
            }
            $this->propagateHydrationKeys($model, $entity, $targetType, (int) $id);
            $evaluated++;
            if ($this->childrenMatch($entity)) {
                $anyMatched = true;
                if ($mode === self::MATCH_ANY || $mode === self::MATCH_NONE) {
                    break;
                }
            } else {
                $allMatched = false;
                if ($mode === self::MATCH_ALL) {
                    break;
                }
            }
        }

        return match ($mode) {
            self::MATCH_ALL => $allMatched && $evaluated > 0,
            self::MATCH_NONE => !$anyMatched,
            default => $anyMatched,
        };
    }

    /**
     * Aggregate the child conditions against a single hydrated target entity
     * (aggregator all/any). Kept separate from validateModel() because that
     * method reads getValue() as the expected boolean, which here is the
     * EXISTS/NOT-EXISTS polarity, not the child aggregation target.
     */
    private function childrenMatch(DataObject $entity): bool
    {
        $all = $this->getAggregator() === 'all';
        foreach ($this->getFilledConditions() as $condition) {
            $validated = (bool) $condition->validate($entity);
            if ($all && !$validated) {
                return false;
            }
            if (!$all && $validated) {
                return true;
            }
        }
        return $all;
    }
}
