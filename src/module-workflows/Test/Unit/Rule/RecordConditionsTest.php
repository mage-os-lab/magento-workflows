<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Rule;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Conditions of the record types that only describe their fields.
 */
class RecordConditionsTest extends TestCase
{
    private function field(string $attribute, string $operator = '==', mixed $value = null): AbstractField
    {
        $registry = new StubTriggerRegistry([], ['coupon' => ['type' => 'coupon', 'label' => 'Coupon', 'fields' => [
            ['name' => 'code', 'label' => 'Coupon code', 'sample' => 'WELCOME10'],
            ['name' => 'times_used', 'label' => 'Times used', 'sample' => '0'],
            ['name' => 'is_active', 'label' => 'Active', 'sample' => '1'],
        ]]]);
        $context = (new \ReflectionClass(Context::class))->newInstanceWithoutConstructor();
        $field = new class ($context, $registry) extends AbstractField {
            public const ENTITY_TYPE = 'coupon';
            protected const INPUT_TYPES = ['times_used' => 'numeric', 'is_active' => 'boolean'];
        };
        $field->setAttribute($attribute);
        $field->setOperator($operator);
        $field->setValue($value);
        return $field;
    }

    public function testOffersTheDescribedFieldsWithTheirInputs(): void
    {
        $options = $this->field('code')->loadAttributeOptions()->getAttributeOption();
        $this->assertSame(['code', 'times_used', 'is_active'], array_keys($options));
        $this->assertSame('Coupon code', (string) $options['code']);

        $this->assertSame('string', $this->field('code')->getInputType());
        $this->assertSame('numeric', $this->field('times_used')->getInputType());
        $this->assertSame('select', $this->field('is_active')->getValueElementType());
        $this->assertCount(2, $this->field('is_active')->getValueSelectOptions());
        $this->assertSame([], $this->field('code')->getValueSelectOptions());
    }

    public function testChecksTheRecord(): void
    {
        $record = new DataObject(['code' => 'WELCOME10', 'times_used' => '3']);

        $this->assertTrue($this->field('code', '==', 'WELCOME10')->validate($record));
        $this->assertTrue($this->field('times_used', '>=', '2')->validate($record));
        $this->assertFalse($this->field('times_used', '>=', '4')->validate($record));
        $this->assertFalse($this->field('is_active', '==', '1')->validate($record));
    }
}
