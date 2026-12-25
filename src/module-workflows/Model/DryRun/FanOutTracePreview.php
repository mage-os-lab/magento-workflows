<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\Workflows\Model\Engine\FanOutExpander;
use MageOS\Workflows\Model\Relation\RelationContext;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * Counts the records a workflow with "fan_out" would run for, like FanOutExpander finds them. The
 * record of the test is the one the trigger is about, not one of those.
 */
class FanOutTracePreview
{
    private const SAMPLE_SIZE = 3;

    public function __construct(
        private readonly RelationPool $relationPool,
        private readonly RelationContext $relationContext,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @return array{
     *   relation: string,
     *   source_type?: string,
     *   target_type?: string,
     *   would_dispatch?: int,
     *   sample_target_ids?: int[],
     *   truncated?: bool,
     *   note?: string
     * }|null null when the workflow does not fan out
     */
    public function build(?string $fanOutJson, ?int $sourceEntityId): ?array
    {
        if ($fanOutJson === null || trim($fanOutJson) === '') {
            return null;
        }
        $config = json_decode($fanOutJson, true);
        $relationCode = is_array($config) ? ($config['relation'] ?? null) : null;
        if (!is_string($relationCode) || $relationCode === '') {
            return null;
        }
        if (!$this->relationPool->has($relationCode)) {
            return ['relation' => $relationCode, 'would_dispatch' => 0, 'note' => 'unknown_relation'];
        }

        $relation = $this->relationPool->get($relationCode);
        $node = [
            'relation' => $relationCode,
            'source_type' => $relation->getSourceEntityType(),
            'target_type' => $relation->getTargetEntityType(),
        ];

        if ($sourceEntityId === null || $sourceEntityId <= 0) {
            return $node + ['would_dispatch' => 0, 'note' => 'no_source_entity'];
        }

        $source = $this->hydrationProvider->getEntity($relation->getSourceEntityType(), $sourceEntityId, false);
        if ($source === null) {
            return $node + ['would_dispatch' => 0, 'note' => 'source_not_found'];
        }
        $source->setData(HydrationProviderInterface::KEY_ENTITY_TYPE, $relation->getSourceEntityType());
        if ((int) $source->getData('entity_id') <= 0) {
            $source->setData('entity_id', $sourceEntityId);
        }

        try {
            $ids = $this->relationContext->resolveAll($relationCode, $source);
        } catch (\Throwable) {
            return $node + ['would_dispatch' => 0, 'note' => 'lookup_failed'];
        }

        $cap = $this->effectiveCap(is_array($config) && is_numeric($config['cap'] ?? null) ? (int) $config['cap'] : null);
        $truncated = count($ids) > $cap;
        if ($truncated) {
            $ids = array_slice($ids, 0, $cap);
        }

        return $node + [
            'would_dispatch' => count($ids),
            'sample_target_ids' => array_slice($ids, 0, self::SAMPLE_SIZE),
            'truncated' => $truncated,
        ];
    }

    private function effectiveCap(?int $perWorkflowCap): int
    {
        $global = (int) $this->scopeConfig->getValue(FanOutExpander::CONFIG_FAN_OUT_CAP);
        if ($global <= 0) {
            $global = FanOutExpander::DEFAULT_FAN_OUT_CAP;
        }
        if ($perWorkflowCap === null || $perWorkflowCap <= 0) {
            return $global;
        }
        return min($perWorkflowCap, $global);
    }
}
