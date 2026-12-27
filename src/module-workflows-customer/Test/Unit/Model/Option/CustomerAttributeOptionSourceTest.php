<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Model\Option;

use MageOS\WorkflowsCustomer\Model\CustomerAttributes;
use MageOS\WorkflowsCustomer\Model\Option\CustomerAttributeOptionSource;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeColumns;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerMetadata;
use PHPUnit\Framework\TestCase;

/**
 * The customer_attributes option source (F6) backing customer.set_attribute's
 * attribute_code picker: "Label (code)" rows, the action's security denylist
 * excluded (read from the module's real etc/di.xml so config and picker cannot
 * drift apart), plus the inherited substring filter and 50-row cap.
 */
class CustomerAttributeOptionSourceTest extends TestCase
{
    /**
     * @param array<int, array{0: string, 1: string}> $attributes code, label pairs
     * @param string[]|null $denied
     */
    private function source(array $attributes, ?array $denied = null): CustomerAttributeOptionSource
    {
        $rows = [];
        foreach ($attributes as [$code, $label]) {
            $rows[$code] = ['frontend_label' => $label];
        }
        $metadata = new FakeCustomerMetadata($rows);

        return new CustomerAttributeOptionSource(
            $metadata,
            new CustomerAttributes($metadata, new FakeColumns(), $denied ?? $this->shippedDenylist())
        );
    }

    /**
     * @return string[]
     */
    private function shippedDenylist(): array
    {
        return FakeCustomerMetadata::shippedDenylist();
    }

    public function testCodeIsTheRegisteredSourceCode(): void
    {
        $this->assertSame('customer_attributes', $this->source([])->getCode());
    }

    public function testLabelCarriesBothTheLabelAndTheCode(): void
    {
        $options = $this->source([['loyalty_tier', 'Loyalty Tier'], ['kvk_number', '  ']])->fetch();

        $this->assertSame([
            ['value' => 'loyalty_tier', 'label' => 'Loyalty Tier (loyalty_tier)'],
            // No frontend label on this custom attribute: the code alone.
            ['value' => 'kvk_number', 'label' => 'kvk_number'],
        ], $options);
    }

    public function testShippedDenylistIsExcludedFromThePicker(): void
    {
        $denied = $this->shippedDenylist();
        $this->assertTrue($denied !== [], 'shipped denylist must not be empty');

        $rows = [['loyalty_tier', 'Loyalty Tier']];
        foreach ($denied as $code) {
            $rows[] = [$code, ucfirst($code)];
        }
        $values = array_column($this->source($rows)->all(), 'value');

        $this->assertSame(['loyalty_tier'], $values, 'a code the action would refuse must never be offered');
    }

    public function testDenylistExclusionIsCaseInsensitive(): void
    {
        $values = array_column($this->source([['Password_Hash', 'Password'], ['EMAIL', 'Email']])->all(), 'value');

        $this->assertSame([], $values);
    }

    public function testQueryFiltersOverCodeAndLabel(): void
    {
        $source = $this->source([['loyalty_tier', 'Loyalty Tier'], ['taxvat', 'VAT Number']], denied: []);

        $this->assertSame('taxvat', $source->fetch('vat num')[0]['value'], 'label match');
        $this->assertSame('loyalty_tier', $source->fetch('LOYALTY')[0]['value'], 'code match, case-insensitive');
        $this->assertSame([], $source->fetch('no_such_attribute'));
    }

    public function testResultsAreCappedWhileAllStaysComplete(): void
    {
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = ['attr_' . $i, 'Attribute ' . $i];
        }
        $source = $this->source($rows, denied: []);

        $this->assertCount(50, $source->fetch(), 'the type-ahead endpoint stays capped');
        $this->assertCount(120, $source->all());
        $this->assertTrue($source->hasValue('attr_119'));
    }
}
