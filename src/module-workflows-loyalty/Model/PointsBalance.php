<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Model;

use MageOS\Loyalty\Model\Points;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * The points a customer has right now
 */
class PointsBalance implements AggregateProviderInterface
{
    public function __construct(
        private readonly Points $points
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAttributeMetadata(): array
    {
        return ['loyalty_points' => ['label' => 'Loyalty Points', 'input_type' => 'numeric']];
    }

    public function getAggregates(int $entityId): array
    {
        return ['loyalty_points' => $this->points->getBalance($entityId)];
    }
}
