<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;

class AbstractWorkflowConditionTest extends TestCase
{
    private AbstractWorkflowCondition $condition;

    public function setUp(): void
    {
        // Use a minimal concrete subclass for testing. Real Magento's
        // AbstractCondition requires a Rule Context (the shim let a bare data
        // array through); the tested behavior never uses it, so pass a Context
        // double with an empty constructor.
        $this->condition = new class extends AbstractWorkflowCondition {
            public function __construct() {
                parent::__construct(new class extends Context {
                    public function __construct() {}
                }, []);
            }
            public function loadAttributeOptions() { return $this; }
            public function getInputType() { return 'string'; }
            public function getValueElementType() { return 'text'; }
        };
    }

    /**
     * What a condition found is shown with the run
     */
    public function testNeverReadsASecretOfTheRecord(): void
    {
        $order = new DataObject(['giftcard_code' => 'E8213F19AD44C0B7', 'status' => 'new']);
        $this->condition->setData('attribute', 'giftcard_code')->setData('operator', '{}')->setData('value', 'E8');

        $this->assertFalse($this->condition->validate($order));
        $this->assertSame([null], $this->condition->getFoundValues());

        $this->condition->setData('attribute', 'status')->setData('operator', '==')
            ->unsetData('value_parsed')->setData('value', 'new');
        $this->assertTrue($this->condition->validate($order));
    }

    /**
     * Test validateAttribute returns false for null when operator is '=='
     */
    public function testValidateAttributeNullWithEqualsOperator(): void
    {
        $this->condition->setOperator('==');
        $result = $this->condition->validateAttribute(null);
        $this->assertFalse($result);
    }

    /**
     * Test validateAttribute returns true for null when operator is '!='
     */
    public function testValidateAttributeNullWithNotEqualsOperator(): void
    {
        $this->condition->setOperator('!=')->setValue('5');
        $result = $this->condition->validateAttribute(null);
        $this->assertTrue($result);
    }

    /**
     * Test validateAttribute returns true for null when operator is '!{}'
     */
    public function testValidateAttributeNullWithNotContainsOperator(): void
    {
        $this->condition->setOperator('!{}')->setValue('5');
        $result = $this->condition->validateAttribute(null);
        $this->assertTrue($result);
    }

    /**
     * Test validateAttribute returns true for null when operator is '!()'
     */
    public function testValidateAttributeNullWithNotInOperator(): void
    {
        $this->condition->setOperator('!()')->setValue('5');
        $result = $this->condition->validateAttribute(null);
        $this->assertTrue($result);
    }

    /**
     * "Is subscribed is No" must match a customer who isn't
     */
    public function testNoMatchesFalse(): void
    {
        $this->condition->setData('operator', '==')->setData('value', '0');
        $this->assertTrue($this->condition->validateAttribute(false));
        $this->assertFalse($this->condition->validateAttribute(true));
    }

    public function testYesMatchesTrue(): void
    {
        $this->condition->setData('operator', '==')->setData('value', '1');
        $this->assertTrue($this->condition->validateAttribute(true));
        $this->assertFalse($this->condition->validateAttribute(false));
    }

    /**
     * Test validate with missing attribute returns false
     */
    public function testValidateEmptyAttribute(): void
    {
        $this->condition->setAttribute('');
        $model = new DataObject(['key' => 'value']);
        $result = $this->condition->validate($model);
        $this->assertFalse($result);
    }


    private function conditionOf(string $inputType, string $zone = 'UTC'): AbstractWorkflowCondition
    {
        return new class ($inputType, $zone) extends AbstractWorkflowCondition {
            public function __construct(private readonly string $type, string $zone) {
                parent::__construct(new class ($zone) extends Context {
                    public function __construct(private readonly string $zone) {}
                    public function getLocaleDate() { return new StubTimezone($this->zone); }
                }, []);
            }
            public function getInputType() { return $this->type; }
        };
    }

    public function testDatesAreDaysOfTheShop(): void
    {
        $lateInUtc = '2026-12-20 23:30:00';
        $threeDaysAgo = gmdate('Y-m-d H:i:s', strtotime('-3 days'));
        $cases = [
            // Half past midnight in Berlin
            ['Europe/Berlin', $lateInUtc, '2026-12-21', ['==', '>=', '<=']],
            ['Europe/Berlin', $lateInUtc, '2026-12-20', ['!=', '>', '>=']],
            ['America/Los_Angeles', $lateInUtc, '2026-12-20', ['==', '>=', '<=']],
            // A day without a time is the same everywhere, such as a birthday or the start of a special price
            ['America/Los_Angeles', '2026-12-20', '2026-12-20', ['==', '>=', '<=']],
            ['America/Los_Angeles', '2026-12-20 00:00:00', '2026-12-20', ['==', '>=', '<=']],
            // The editor of Magento stores the value with a time
            ['Europe/Berlin', $lateInUtc, '2026-12-21 00:00:00', ['==', '>=', '<=']],
            ['Europe/Berlin', $threeDaysAgo, '-3 days', ['==', '>=', '<=']],
            ['Europe/Berlin', $threeDaysAgo, '- 2 days', ['!=', '<', '<=']],
        ];
        foreach ($cases as [$zone, $found, $value, $matching]) {
            foreach (['==', '!=', '>', '>=', '<', '<='] as $operator) {
                $condition = $this->conditionOf('date', $zone)->setData('operator', $operator)->setData('value', $value);
                $this->assertSame(
                    in_array($operator, $matching, true),
                    $condition->validateAttribute($found),
                    "$found $operator $value in $zone"
                );
            }
        }
    }

    public function testARelativeDateIsStoredAsItIs(): void
    {
        $condition = $this->conditionOf('date')->setData('value', '- 30 days');
        $this->assertSame('- 30 days', $condition->getValue());
    }

    public function testDatesAreBeforeOrAfterInsteadOfLessOrMore(): void
    {
        $condition = $this->conditionOf('date');
        $labels = array_map('strval', array_column($condition->getOperatorSelectOptions(), 'label', 'value'));
        $this->assertSame(
            ['is', 'is after', 'is on or before', 'is empty'],
            [$labels['=='], $labels['>'], $labels['<='], $labels['empty']]
        );
        $condition->setOperator('<');
        $this->assertSame('is before', (string) $condition->getOperatorName());
    }

    public function testNamesHaveTheirOwnComparisons(): void
    {
        $condition = $this->conditionOf('tags');
        $this->assertSame(
            [
                '()' => 'contains any of', '{}' => 'contains all of', '!()' => 'contains none of',
                'empty' => 'is empty', '!empty' => 'is not empty',
            ],
            array_map('strval', array_column($condition->getOperatorSelectOptions(), 'label', 'value'))
        );
        $condition->setOperator('{}')->setValue('vip, New');
        $this->assertSame('contains all of', (string) $condition->getOperatorName());
        $this->assertTrue($condition->validateAttribute('new, Call back, VIP'));
        $this->assertFalse($condition->validateAttribute('VIP'));
        $this->assertFalse($condition->validateAttribute(null));
        $condition->setOperator('!()');
        $this->assertTrue($condition->validateAttribute(null));
        $condition->setOperator('empty');
        $this->assertTrue($condition->validateAttribute(null));
        $this->assertFalse($condition->validateAttribute('VIP'));
    }

    /**
     * A workflow that cancels orders must not cancel all of them because somebody forgot a value
     */
    public function testComparingWithNothingNeverMatches(): void
    {
        foreach (['==', '!=', '>', '<', '>=', '<=', '{}', '!{}', '()', '!()'] as $operator) {
            foreach (['', ' ', null, false, [], ['']] as $nothing) {
                $this->condition->setOperator($operator)->setValue($nothing);
                foreach ([null, '', '0', 'anna@example.com', ['a']] as $found) {
                    $this->assertFalse($this->condition->validateAttribute($found), $operator);
                }
            }
        }
        $this->condition->setOperator('==')->setValue('0');
        $this->assertTrue($this->condition->validateAttribute('0'), 'Zero is a value');
    }

    public function testIsEmpty(): void
    {
        foreach ([null, '', ' ', [], 'no_selection'] as $nothing) {
            $this->assertTrue($this->condition->setOperator('empty')->validateAttribute($nothing));
            $this->assertFalse($this->condition->setOperator('!empty')->validateAttribute($nothing));
        }
        foreach (['0', 0, 'a', ['a'], false] as $value) {
            $this->assertFalse($this->condition->setOperator('empty')->validateAttribute($value));
            $this->assertTrue($this->condition->setOperator('!empty')->validateAttribute($value));
        }
    }

    public function testMailAddressesAreNotMoreThanSomething(): void
    {
        $this->assertSame(
            ['is', 'is not', 'contains', 'does not contain', 'is one of', 'is not one of', 'is empty', 'is not empty'],
            array_map('strval', array_column($this->condition->getOperatorSelectOptions(), 'label'))
        );
    }
}
