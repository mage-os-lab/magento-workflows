<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute as OrderAttribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Quote\Attribute as CartAttribute;
use MageOS\WorkflowsSales\Model\Search\CartSource;
use MageOS\WorkflowsSales\Model\Search\OrderSource;
use PHPUnit\Framework\TestCase;

/**
 * "Order Total" in a condition, a "Get Orders" step and an email is the same thing, so it has the same name
 *
 * @magentoAppArea adminhtml
 */
class FieldNamesTest extends TestCase
{
    public function testAFieldHasTheSameNameEverywhere(): void
    {
        $this->assertSame([], $this->findOtherNames('sales_order', OrderAttribute::class, OrderSource::class));
        // Among the values of a cart, "Coupon code" would be mistaken for a code the workflow has created
        $this->assertSame(['coupon_code'], $this->findOtherNames('quote', CartAttribute::class, CartSource::class));
    }

    /**
     * @return string[] fields that a condition or a search calls differently than the list of values
     */
    private function findOtherNames(string $entityType, string $condition, string $source): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $fields = $objectManager->get(TriggerRegistry::class)->getEntity($entityType)['fields'];
        $conditions = $objectManager->create($condition)->loadAttributeOptions()->getAttributeOption();
        $searched = $objectManager->create($source)->getFields();
        $other = [];
        foreach ($fields as ['name' => $field, 'label' => $label]) {
            $names = array_filter([$conditions[$field] ?? null, ($searched[$field] ?? null)?->label]);
            foreach ($names as $name) {
                if (strcasecmp((string) $name, (string) __($label)) !== 0) {
                    $other[] = $field;
                }
            }
        }
        return array_values(array_unique($other));
    }
}
