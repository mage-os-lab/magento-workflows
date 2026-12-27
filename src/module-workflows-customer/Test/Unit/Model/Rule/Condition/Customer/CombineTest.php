<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Model\Rule\Condition\Customer;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Test\Unit\Stub\StubDataObjectFactory;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Attribute;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Combine;
use PHPUnit\Framework\TestCase;

class CombineTest extends TestCase
{
    public function testTakesThePermissionForTheCustomerOfAnOrder(): void
    {
        $this->assertTrue($this->validate('sales_order', []));
        $this->assertTrue($this->validate('customer', ['sales_order']));
        try {
            $this->validate('sales_order', ['customer']);
            $this->fail('Shows a customer without permission');
        } catch (AuthorizationException $e) {
            $this->assertTrue($e->getMessage() !== '');
        }
    }

    /**
     * @param string[] $denied
     */
    private function validate(string $entityType, array $denied): bool
    {
        $combine = new Combine(
            new class extends Context {
                public function __construct()
                {
                }
            },
            new class extends Attribute {
                public function __construct()
                {
                }
            },
            new RelationPool([]),
            new StubRecordAccess(true, $denied),
            new AggregateProviderPool(),
            new StubDataObjectFactory()
        );
        $customer = new DataObject(['entity_id' => 7]);

        return $combine->validate(new DataObject([
            'customer_id' => 7,
            HydrationProviderInterface::KEY_ENTITY_TYPE => $entityType,
            HydrationProviderInterface::KEY_PROVIDER => new StubHydrationProvider(['customer:7' => $customer]),
        ]));
    }
}
