<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\WorkflowsScheduler\Model\ConditionToSearchCriteria;
use MageOS\WorkflowsScheduler\Model\RecordIdFilterInterface;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\PlainFilterBuilder;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\PlainFilterGroupBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Whatever the database filters out must not match the conditions either, so
 * anything the two could judge differently has to be left out.
 */
class ConditionToSearchCriteriaTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $conditions
     * @return string[][] groups of "field condition value"
     */
    private function filters(array $conditions, string $aggregator = 'all', string $value = '1'): array
    {
        $connection = new class {
            /** @return array<string, array{DATA_TYPE: string}> */
            public function describeTable(string $table): array
            {
                return $table !== 'sales_order' ? [] : [
                    'status' => ['DATA_TYPE' => 'varchar'],
                    'customer_email' => ['DATA_TYPE' => 'varchar'],
                    'grand_total' => ['DATA_TYPE' => 'decimal'],
                    'created_at' => ['DATA_TYPE' => 'timestamp'],
                ];
            }
        };
        $eavConfig = new class extends EavConfig {
            public function __construct()
            {
            }

            public function getAttribute($entityType, $code = null)
            {
                return new DataObject();
            }
        };
        $groups = (new ConditionToSearchCriteria(
            new PlainFilterBuilder(),
            new PlainFilterGroupBuilder(),
            new FakeResourceConnection($connection),
            $eavConfig,
            ['sales_order' => 'sales_order'],
            ['sales_order' => ['tags' => new class implements RecordIdFilterInterface {
                public function getRecordIds(string $operator, mixed $value): ?Expression
                {
                    return $operator === '!()' ? null : new Expression("SELECT $value");
                }
            }]]
        ))->getFilterGroups(
            (string) json_encode(['aggregator' => $aggregator, 'value' => $value, 'conditions' => $conditions]),
            'sales_order'
        );

        return array_map(
            static fn ($group): array => array_map(
                static fn ($filter): string => $filter->getField() . ' ' . $filter->getConditionType() . ' '
                    . implode(',', (array) $filter->getValue()),
                $group->getFilters()
            ),
            $groups
        );
    }

    private function condition(string $attribute, string $operator, mixed $value): array
    {
        return ['type' => 'Attribute', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    public function testColumnsBecomeFilters(): void
    {
        $this->assertSame(
            [['status eq pending'], ['status in pending,holded'], ['grand_total gteq 100'], ['grand_total lteq 5']],
            $this->filters([
                $this->condition('status', '==', 'pending'),
                $this->condition('status', '()', 'pending, holded'),
                $this->condition('grand_total', '>', '100'),
                $this->condition('grand_total', '<=', '5'),
            ])
        );
    }

    public function testAnIdFilterFindsWhatIsNoColumn(): void
    {
        $tags = $this->condition('tags', '()', 'VIP');
        $none = $this->condition('tags', '!()', 'VIP');
        $status = $this->condition('status', '==', 'pending');

        $this->assertSame([['entity_id in SELECT VIP'], ['status eq pending']], $this->filters([$tags, $none, $status]));
        $this->assertSame([['entity_id in SELECT VIP', 'status eq pending']], $this->filters([$tags, $status], 'any'));
        $this->assertSame([], $this->filters([$none, $status], 'any'));
    }

    public function testADayMoreOnEachSideIsEnoughForEveryTimeZone(): void
    {
        $this->assertSame(
            [
                ['created_at lteq ' . gmdate('Y-m-d', strtotime('-2 days')) . ' 23:59:59'],
                ['created_at gteq ' . gmdate('Y-m-d', strtotime('-4 days'))],
                ['created_at gteq 2026-01-14'],
            ],
            $this->filters([
                $this->condition('created_at', '<=', '-3 days'),
                $this->condition('created_at', '>', '- 3 days'),
                $this->condition('created_at', '>=', '2026-01-15'),
            ])
        );
    }

    public function testWhatTheDatabaseCantDecideIsLeftOut(): void
    {
        $this->assertSame([['status eq pending']], $this->filters([
            $this->condition('status', '==', 'pending'),
            $this->condition('status', '!=', 'closed'),
            $this->condition('customer_email', '{}', '@example.com'),
            $this->condition('customer_email', '>', 'm'),
            $this->condition('created_at', '==', '2026-01-15'),
            $this->condition('shipping_country', '==', 'DE'),
            $this->condition('status', '==', ''),
            $this->condition('grand_total', '==', '{{ trigger.total_paid }}'),
            $this->condition('total_paid', '>=', '{{ trigger.grand_total }}'),
            ['type' => TriggerData::class, 'attribute' => 'status', 'operator' => '==', 'value' => 'closed'],
            ['type' => 'Combine', 'attribute' => 'status', 'operator' => '==', 'value' => '1', 'conditions' => []],
        ]));
    }

    public function testAnyNeedsAllConditions(): void
    {
        $status = $this->condition('status', '==', 'pending');
        $total = $this->condition('grand_total', '>=', '100');
        $country = $this->condition('shipping_country', '==', 'DE');

        $this->assertSame([['status eq pending', 'grand_total gteq 100']], $this->filters([$status, $total], 'any'));
        $this->assertSame([], $this->filters([$status, $country], 'any'));
    }

    public function testConditionsThatMustBeFalseAreNotFilters(): void
    {
        $this->assertSame([], $this->filters([$this->condition('status', '==', 'pending')], 'all', '0'));
    }

    public function testNoConditionsMeansNoFilters(): void
    {
        $this->assertSame([], $this->filters([]));
        $this->assertSame([], $this->filters([], 'any'));
    }
}
