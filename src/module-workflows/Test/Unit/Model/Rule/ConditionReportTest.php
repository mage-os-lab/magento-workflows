<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Rule\ConditionReport;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\ValueReader;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;

class ConditionReportTest extends TestCase
{
    private function leaf(
        string $attribute,
        string $operator,
        string $value,
        string $zone = 'UTC'
    ): AbstractWorkflowCondition
    {
        $context = (new \ReflectionClass(Context::class))->newInstanceWithoutConstructor();
        $leaf = new class ($context, $zone) extends AbstractWorkflowCondition {
            public function __construct(Context $context, string $zone)
            {
                $this->_localeDate = new StubTimezone($zone);
                $this->setData('operator_option', ['==' => 'is', '>' => 'is greater than']);
            }

            public function getAttributeName()
            {
                return ucfirst((string) $this->getAttribute());
            }

            public function getOperatorName()
            {
                return $this->getData('operator_option')[$this->getOperator()];
            }

            public function getValueName()
            {
                return $this->getAttribute() === 'status' ? 'Pending' : $this->getData('value');
            }

            public function getValueElementType()
            {
                return $this->getAttribute() === 'status' ? 'select' : 'text';
            }

            public function getInputType()
            {
                return 'string';
            }

            public function getValueSelectOptions()
            {
                return [['value' => 'pending', 'label' => 'Pending'], ['value' => 'holded', 'label' => 'On Hold']];
            }
        };
        return $leaf->setData('attribute', $attribute)->setData('operator', $operator)->setData('value', $value);
    }

    /**
     * @param array<int, object> $conditions
     */
    private function combine(array $conditions, ?string $label = null): AbstractWorkflowCombine
    {
        $context = (new \ReflectionClass(Context::class))->newInstanceWithoutConstructor();
        return (new class ($context, $label) extends AbstractWorkflowCombine {
            public function __construct(Context $context, private readonly ?string $label)
            {
                $this->setData('aggregator', 'all')->setData('value', 1);
            }

            public function getCheckLabel(): ?string
            {
                return $this->label;
            }

            public function validate(DataObject $model): bool
            {
                return $this->setCheckResult($this->validateModel($model));
            }

            public function getValueName()
            {
                return 'FOUND';
            }
        })->setData('conditions', $conditions);
    }

    public function testZeroIsNotNothing(): void
    {
        $tree = $this->combine([$this->leaf('count', '>', '0'), $this->leaf('name', '==', '')]);
        $tree->validate(new DataObject(['count' => 3, 'name' => '']));

        $this->assertSame(['0', 'nothing'], array_column(ConditionReport::fromTree($tree), 'expected'));
    }

    public function testShowsTheFoundValueOfEveryConditionEvenAfterTheResultIsClear(): void
    {
        $tree = $this->combine([
            $this->leaf('status', '==', 'pending'),
            $this->leaf('total', '==', '5'),
            $this->combine([$this->leaf('sku', '==', 'A')], 'An item'),
        ]);
        $this->assertFalse($tree->validate(new DataObject(['status' => 'holded', 'total' => '39.0000', 'sku' => null])));

        $this->assertSame([
            ['path' => '0', 'label' => 'Status', 'operator' => 'is', 'expected' => 'Pending', 'actual' => 'On Hold',
                'matched' => false, 'checked' => true],
            ['path' => '1', 'label' => 'Total', 'operator' => 'is', 'expected' => '5', 'actual' => '39.00',
                'matched' => false, 'checked' => true],
            ['path' => '2', 'label' => 'An item', 'operator' => 'found', 'expected' => '', 'actual' => null,
                'matched' => false, 'checked' => true],
            ['path' => '2.0', 'label' => 'Sku', 'operator' => 'is', 'expected' => 'A', 'actual' => null,
                'matched' => false, 'checked' => true],
        ], ConditionReport::fromTree($tree));
    }

    public function testValuesReadAsPeopleKnowThem(): void
    {
        $tree = $this->combine([
            $this->leaf('grand_total', '>', '50'),
            $this->leaf('created_at', '>', '-3 days'),
            $this->leaf('status', '==', 'holded'),
        ]);
        $tree->validate(new DataObject([
            'grand_total' => '708.0000',
            'created_at' => '2026-12-24',
            'status' => 'holded',
        ]));
        $reader = new ValueReader(new ReadableValue(new ActionPool()), new ShopFormat(), static fn (): mixed => null, 'sales_order');

        $this->assertSame(
            [
                ['is greater than', '$50.00', '$708.00'],
                ['is after', gmdate('M j, Y', strtotime('-3 days')), 'Dec 24, 2026'],
                ['is', 'On Hold', 'On Hold'],
            ],
            array_map(
                static fn (array $check): array => [$check['operator'], $check['expected'], $check['actual']],
                ConditionReport::fromTree($tree, '', true, $reader)
            )
        );
    }

    /**
     * It is never the same day in these two zones
     */
    public function testARelativeDateIsADayOfTheShop(): void
    {
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
            $tree = $this->combine([$this->leaf('created_at', '>', '-3 days', $zone)]);
            $tree->validate(new DataObject(['created_at' => '2026-12-24']));
            $shopFormat = new ShopFormat(new \DateTimeZone($zone));
            $reader = new ValueReader(
                new ReadableValue(new ActionPool()),
                $shopFormat,
                static fn (): mixed => null,
                'sales_order'
            );

            $this->assertSame(
                $shopFormat->formatDate($shopFormat->parseDate('-3days'), 'medium'),
                ConditionReport::fromTree($tree, '', true, $reader)[0]['expected']
            );
        }
    }

    public function testARealRunSaysWhichConditionsItDidNotLookAt(): void
    {
        $tree = $this->combine([
            $this->leaf('status', '==', 'pending'),
            $this->leaf('total', '==', '5'),
            $this->combine([$this->leaf('sku', '==', 'A')], 'An item'),
        ]);
        $tree->validate(new DataObject(['status' => 'holded', 'total' => '39.0000', 'sku' => null]));

        $checks = ConditionReport::fromTree($tree, '', false);
        $this->assertSame(
            ['0' => true, '1' => false, '2' => false, '2.0' => false],
            array_column($checks, 'checked', 'path')
        );
        $this->assertSame([null, false], [$checks[1]['actual'], $checks[1]['matched']]);
    }

    public function testMarksWhatFailedInAGroupWhereAnotherConditionWasEnough(): void
    {
        $any = $this->combine([$this->leaf('status', '==', 'pending'), $this->leaf('sku', '==', 'A')]);
        $any->setData('aggregator', 'any');
        $tree = $this->combine([$any, $this->leaf('total', '==', '5')]);

        $this->assertFalse($tree->validate(new DataObject(['status' => 'holded', 'sku' => 'A', 'total' => '39'])));
        $this->assertSame(['0.0' => true], array_column(ConditionReport::fromTree($tree), 'group_matched', 'path'));

        $this->assertFalse($tree->validate(new DataObject(['status' => 'holded', 'sku' => 'B', 'total' => '5'])));
        $this->assertSame([], array_column(ConditionReport::fromTree($tree), 'group_matched', 'path'));
    }

    public function testAMatchIsReportedAsOne(): void
    {
        $tree = $this->combine([$this->leaf('status', '==', 'pending')]);
        $this->assertTrue($tree->validate(new DataObject(['status' => 'pending'])));
        $this->assertTrue(ConditionReport::fromTree($tree)[0]['matched']);
    }
}
