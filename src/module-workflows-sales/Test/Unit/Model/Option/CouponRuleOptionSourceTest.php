<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Model\Option;

use Magento\Framework\DataObject;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\WorkflowsSales\Model\Coupon\RuleCreator;
use MageOS\WorkflowsSales\Model\Option\CouponRuleOptionSource;
use PHPUnit\Framework\TestCase;

class CouponRuleOptionSourceTest extends TestCase
{
    public function testOnlyRulesThatCreateCodesAreOffered(): void
    {
        $source = $this->source();
        $this->assertSame([['value' => '1', 'label' => 'Good'], ['value' => '5', 'label' => 'Ends later']], $source->fetch());
        $this->assertSame([['value' => '5', 'label' => 'Ends later']], $source->fetch('later'));
        $this->assertSame([], $source->fetch('Without codes'));
    }

    public function testARuleWorksUntilTheEndOfItsLastDayInTheShop(): void
    {
        foreach (['Pacific/Kiritimati', 'Pacific/Niue'] as $zone) {
            $this->assertCount(1, $this->source([], $zone)->fetch('later'), $zone);
        }
    }

    public function testTheNameOfASavedRuleIsFound(): void
    {
        $source = $this->source();
        $this->assertSame([['value' => '2', 'label' => 'Without codes']], $source->fetch('2'));
        $this->assertTrue($source->hasValue('2'));
        $this->assertFalse($source->hasValue('9'));
    }

    public function testRulesWithTheSameNameCanBeToldApart(): void
    {
        $source = $this->source([['6', '10% off', '1', '1', null], ['7', '10% off', '1', '1', null]]);
        $this->assertSame(
            [['value' => '6', 'label' => '10% off (ID 6)'], ['value' => '7', 'label' => '10% off (ID 7)']],
            $source->fetch('10%')
        );
        $this->assertSame([['value' => '1', 'label' => 'Good']], $source->fetch('Good'));
    }

    public function testTheListSaysWhatADiscountIsWorth(): void
    {
        $names = [
            'Birthday (15% off)' => ['Birthday', 'by_percent', '15.0000'],
            'Birthday 15%' => ['Birthday 15%', 'by_percent', '15.0000'],
            'After 15 orders (15% off)' => ['After 15 orders', 'by_percent', '15.0000'],
            'Welcome ($10.00 off)' => ['Welcome', 'cart_fixed', '10.0000'],
            '$10.00 off' => ['$10.00 off', 'cart_fixed', '10.0000'],
            'Bags ($5.00 off each product)' => ['Bags', 'by_fixed', '5.0000'],
            'Buy 3, get 1 free' => ['Buy 3, get 1 free', 'buy_x_get_y', '1.0000'],
        ];
        $rules = [];
        foreach (array_values($names) as $key => [$name, $action, $amount]) {
            $rules[] = [(string) ($key + 10), $name, '1', '1', null, $action, $amount];
        }

        $this->assertSame(array_keys($names), array_slice(array_column($this->source($rules)->fetch(), 'label'), 2));
    }

    /**
     * @param array<int, array<int, string|null>> $more
     */
    private function source(array $more = [], string $zone = 'UTC'): CouponRuleOptionSource
    {
        $rules = array_map(
            static fn (array $row): DataObject => new DataObject(array_combine(
                ['rule_id', 'name', 'is_active', 'use_auto_generation', 'to_date', 'simple_action', 'discount_amount'],
                $row + [5 => '', 6 => '0']
            )),
            [
                ['1', 'Good', '1', '1', null],
                ['2', 'Without codes', '1', '0', null],
                ['3', 'Switched off', '0', '1', null],
                ['4', 'Over', '1', '1', '2020-01-01'],
                ['5', 'Ends later', '1', '1', (new StubTimezone($zone))->date()->format('Y-m-d')],
                ...$more,
            ]
        );
        return new CouponRuleOptionSource(new class ($rules) extends CollectionFactory {
            public function __construct(private readonly array $rules)
            {
            }

            public function create(array $data = [])
            {
                return new class ($this->rules) extends \ArrayIterator {
                    public function addFieldToSelect(array $fields): self
                    {
                        return $this;
                    }
                };
            }
        }, $this->ruleCreator(), new StubTimezone($zone));
    }

    private function ruleCreator(): RuleCreator
    {
        $creator = (new \ReflectionClass(RuleCreator::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($creator, 'shopFormats'))->setValue($creator, new class extends ShopFormats {
            public function __construct()
            {
            }

            public function get(int $storeId): ShopFormat
            {
                return new ShopFormat();
            }
        });
        return $creator;
    }
}
