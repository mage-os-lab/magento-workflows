<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Lifecycle\ChangedValues;
use MageOS\Workflows\Model\Lifecycle\VersionSummary;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\PlainLanguageRenderer;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Variable\ValueNames;

/**
 * A VersionSummary whose conditions have the operator as their only words
 */
class VersionSummaryFactory
{
    public static function create(ActionPool $actions): VersionSummary
    {
        $triggers = new StubTriggerRegistry([
            'sales.order.created' => ['event' => 'sales.order.created', 'label' => 'Order Created'],
            'quote.abandoned' => ['event' => 'quote.abandoned', 'label' => 'Cart Abandoned'],
        ]);
        $conditions = new class extends ConditionMetaProvider {
            public function __construct()
            {
            }

            public function describe(string $entityType, array $node): ?array
            {
                return ['label' => $node['attribute'] . ' ' . ($node['operator'] ?? '=='), 'input_type' => 'select',
                    'choices' => ['DE'], 'choice_labels' => ['Germany']];
            }
        };
        $names = new StepNames($actions, new StubTriggerRegistry());

        return new VersionSummary($names, new ChangedValues(
            $actions,
            $names,
            new OptionSourcePool([]),
            $conditions,
            new PlainLanguageRenderer($actions, $triggers, new RelationPool([])),
            new ValueNames($triggers),
            new StubStoreManager()
        ));
    }
}
