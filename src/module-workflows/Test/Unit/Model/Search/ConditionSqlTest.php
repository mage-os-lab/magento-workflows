<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Search;

use MageOS\Workflows\Model\Search\ConditionSql;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;

class ConditionSqlTest extends TestCase
{
    private function build(array $tree, bool $isCheck = false): string
    {
        return (new ConditionSql(new StubTimezone('Europe/Berlin')))->build(
            $tree,
            (new StubRecordSource())->getFields(),
            static fn (string $value): string => "'" . addslashes($value) . "'",
            static fn (string $table): string => 'pre_' . $table,
            $isCheck
        );
    }

    private function leaf(string $field, string $operator, mixed $value = '', bool $isCheck = false): string
    {
        $sql = $this->build(['conditions' => [
            ['type' => ConditionSql::TYPE_FIELD, 'attribute' => $field, 'operator' => $operator, 'value' => $value],
        ]], $isCheck);
        return substr($sql, 1, -1);
    }

    public function testValues(): void
    {
        foreach ([
            ["main.customer_email = 'a@b.c'", 'email', '==', ' a@b.c '],
            ["NOT IFNULL((main.customer_email = 'x'), 0)", 'email', '!=', 'x'],
            ["main.customer_email LIKE '%50\\\\%\\\\_%'", 'email', '{}', '50%_'],
            ["main.customer_email IN ('a', 'b')", 'email', '()', 'a, b,,'],
            ["main.customer_email IN ('a,b', 'c')", 'email', '()', ['a,b', 'c']],
            ['main.grand_total >= 100.5', 'total', '>=', '100.5'],
            ['main.grand_total IN (1, 2)', 'total', '()', '1,2'],
            ["main.status = 'new'", 'status', '==', 'new'],
            ['main.is_guest = 1', 'guest', '==', '1'],
            ['NOT IFNULL((main.is_guest = 1), 0)', 'guest', '==', '0'],
            ["FIND_IN_SET('1', main.rule_ids) OR FIND_IN_SET('2', main.rule_ids)", 'rules', '()', ['1', '2']],
            ["main.entity_id IN (SELECT order_id FROM pre_sales_order_item WHERE sku = 'A')", 'sku', '==', 'A'],
            ["main.customer_email IS NULL OR main.customer_email = ''", 'email', 'empty', ''],
            ['NOT (main.grand_total IS NULL)', 'total', '!empty', ''],
            ['NOT IFNULL((main.entity_id IN (SELECT order_id FROM pre_sales_order_item WHERE 1 = 1)), 0)', 'sku', 'empty', ''],
        ] as [$expected, $field, $operator, $value]) {
            $this->assertSame($expected, $this->leaf($field, $operator, $value), "$field $operator");
        }
    }

    public function testNamesInAnotherTable(): void
    {
        $this->assertSame("() 'vip' 'new' pre_tag", $this->leaf('tags', '()', ' VIP, new,,vip'));
        $this->assertSame("!() 'vip' pre_tag", $this->leaf('tags', '!()', ['VIP']));
        // A variable without a value
        $this->assertSame('1 = 0', $this->leaf('tags', '()', ''));
        $this->assertSame('1 = 0', $this->leaf('tags', '{}', ' , '));
        $this->assertSame('1 = 0', $this->leaf('tags', '!()', ''));
        try {
            $this->leaf('tags', '==', 'vip');
            $this->fail('This comparison doesn\'t exist');
        } catch (SearchException $e) {
            $this->assertSame('"Tags" can\'t be compared this way.', $e->getMessage());
        }
    }

    public function testDaysAreDaysOfTheShop(): void
    {
        foreach ([
            ["main.created_at >= '2026-12-23 23:00:00' AND main.created_at < '2026-12-24 23:00:00'", '=='],
            ["main.created_at >= '2026-12-23 23:00:00'", '>='],
            ["main.created_at < '2026-12-23 23:00:00'", '<'],
            ["main.created_at >= '2026-12-24 23:00:00'", '>'],
            ["main.created_at < '2026-12-24 23:00:00'", '<='],
        ] as [$expected, $operator]) {
            $this->assertSame($expected, $this->leaf('created', $operator, '2026-12-24'), $operator);
        }
        $this->assertSame(
            "main.dob >= '2026-12-24' AND main.dob < '2026-12-25'",
            $this->leaf('birthday', '==', '2026-12-24')
        );
        // The dates of a run are in UTC
        $this->assertSame("main.created_at > '2026-12-24 10:00:00'", $this->leaf('created', '>', '2026-12-24 10:00:00'));
        $this->assertSame(
            "main.created_at > '2028-02-28 23:00:00'",
            $this->leaf('created', '>', '2028-02-29T01:00:00+02:00')
        );
        $dayAgo = strtotime(substr($this->leaf('created', '>=', '-24 hours'), 20, 19) . ' UTC');
        $this->assertTrue(abs(time() - 86400 - $dayAgo) < 10);
    }

    public function testDaysOfAWorkflowForOneWebsiteAreDaysThere(): void
    {
        $timezone = new class ('America/Los_Angeles') extends StubTimezone {
            public function getConfigTimezone($scopeType = null, $scopeCode = null): string
            {
                return [$scopeType, $scopeCode] === ['website', '2'] ? 'Asia/Tokyo' : parent::getConfigTimezone();
            }
        };
        $find = static fn (array $websiteIds): string => (new ConditionSql($timezone))->build(
            ['conditions' => [['attribute' => 'created', 'operator' => '>=', 'value' => '2026-12-24']]],
            (new StubRecordSource())->getFields(),
            static fn (string $value): string => "'$value'",
            static fn (string $table): string => $table,
            false,
            $websiteIds
        );

        $this->assertStringContainsString("'2026-12-24 08:00:00'", $find([]));
        $this->assertStringContainsString("'2026-12-23 15:00:00'", $find([2, 1]));
    }

    public function testNestedGroups(): void
    {
        $leaf = ['attribute' => 'total', 'operator' => '>', 'value' => '5'];
        $this->assertSame('1 = 1', $this->build([]));
        $this->assertSame(
            '(main.grand_total > 5) AND ((main.grand_total > 5) OR (main.grand_total > 5))',
            $this->build(['aggregator' => 'all', 'conditions' => [
                $leaf,
                ['aggregator' => 'any', 'value' => '1', 'conditions' => [$leaf, $leaf]],
                ['aggregator' => 'any', 'conditions' => []],
            ]])
        );
        $this->assertSame(
            'NOT IFNULL((main.grand_total > 5), 0)',
            $this->build(['aggregator' => 'all', 'value' => '0', 'conditions' => [$leaf]])
        );
    }

    /**
     * A guest has no customer ID: that must not find the orders of all guests
     */
    public function testAnEmptyVariableFindsNothing(): void
    {
        $this->assertSame('1 = 0', $this->leaf('email', '==', ''));
        $this->assertSame('1 = 0', $this->leaf('email', '{}', ''));
        $this->assertSame('1 = 0', $this->leaf('total', '>', ''));
        $this->assertSame('1 = 0', $this->leaf('sku', '!=', ''));
        $this->assertSame('1 = 0', $this->leaf('sku', '!()', ' , '));
        // "None of these applies" would turn that around
        $this->assertSame('1 = 0', $this->build(['aggregator' => 'all', 'value' => '0', 'conditions' => [
            ['attribute' => 'email', 'operator' => '==', 'value' => ''],
        ]]));
    }

    public function testWhatTheDatabaseCannotDoIsRefused(): void
    {
        $leaf = ['attribute' => 'total', 'operator' => '>', 'value' => '5'];
        $deep = $leaf;
        for ($i = 0; $i < 12; $i++) {
            $deep = ['aggregator' => 'all', 'conditions' => [$deep]];
        }
        foreach ([
            ['attribute' => 'orders_count'] + $leaf,
            ['attribute' => 'total) OR (1=1'] + $leaf,
            ['operator' => '> 1 OR'] + $leaf,
            ['operator' => '{}'] + $leaf,
            ['value' => '5 OR 1=1'] + $leaf,
            ['value' => '1e5'] + $leaf,
            ['attribute' => 'created', 'value' => 'next year'] + $leaf,
            ['attribute' => 'created', 'value' => '2026-99-99'] + $leaf,
            ['attribute' => 'created', 'value' => '2026-02-31'] + $leaf,
            ['attribute' => 'created', 'value' => '2026-02-31 13:15:00'] + $leaf,
            ['attribute' => 'created', 'value' => '2026-02-31T10:00:00Z'] + $leaf,
            ['type' => 'MageOS\Workflows\Model\Rule\Condition\TriggerData'] + $leaf,
            ['type' => 'MageOS\WorkflowsSales\Model\Rule\Condition\Order\ItemsFound', 'conditions' => [$leaf]],
            ['aggregator' => 'some', 'conditions' => [$leaf]],
            'total',
            $deep,
        ] as $node) {
            try {
                $this->build(['conditions' => [$node]]);
                $this->fail('Must be refused: ' . json_encode($node));
            } catch (SearchException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
    }

    public function testBeforeARunVariablesAreFineAndEmptyValuesAreNot(): void
    {
        foreach (['email', 'total', 'created', 'birthday', 'status', 'guest', 'rules', 'sku'] as $field) {
            $this->assertTrue($this->leaf($field, '==', '{{ trigger.value }}', true) !== '');
        }
        try {
            $this->leaf('total', '>', ' ', true);
            $this->fail('A condition without a value must be refused');
        } catch (SearchException $e) {
            $this->assertStringContainsString('Grand Total', $e->getMessage());
        }
    }
}
