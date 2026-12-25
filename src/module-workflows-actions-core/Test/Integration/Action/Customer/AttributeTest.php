<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsCustomer\Action\Customer\ClearAttribute;
use MageOS\WorkflowsCustomer\Action\Customer\Delete;
use MageOS\WorkflowsCustomer\Action\Customer\SetAttribute;
use MageOS\WorkflowsCustomer\Action\Customer\SetNote;
use MageOS\WorkflowsCustomer\Model\CustomerNote;

/**
 * @magentoDbIsolation enabled
 */
class AttributeTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testSetsAndClearsABuiltInAttribute(): void
    {
        $ctx = $this->buildContext($this->customerId(), 1);

        $set = $this->resolve(SetAttribute::class);
        $this->assertTrue($set->execute($ctx, ['attribute_code' => 'taxvat', 'value' => 'DE999'])->isSuccess());
        $this->assertSame('DE999', $this->customers()->getById($this->customerId())->getTaxvat());

        $clear = $this->resolve(ClearAttribute::class);
        $this->assertTrue($clear->execute($ctx, ['attribute_code' => 'taxvat'])->isSuccess());
        $this->assertEmpty($this->customers()->getById($this->customerId())->getTaxvat());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testAddsToTheInternalNote(): void
    {
        $ctx = $this->buildContext($this->customerId(), 1);
        $action = $this->resolve(SetNote::class);

        $action->execute($ctx, ['note' => 'VIP']);
        $action->execute($ctx, ['note' => 'Called']);

        $this->assertSame("VIP\nCalled", $this->resolve(CustomerNote::class)->get($this->customerId()));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testDeletesOnlyWithConfirmation(): void
    {
        $customerId = $this->customerId();
        $ctx = $this->buildContext($customerId, 1);
        $action = $this->resolve(Delete::class);

        $this->assertTrue($action->execute($ctx, [])->isFailure());
        $this->assertSame($customerId, $this->customerId());

        $this->assertTrue($action->execute($ctx, ['confirm' => true])->isSuccess());
        $this->expectException(NoSuchEntityException::class);
        $this->customers()->getById($customerId);
    }

    private function customers(): CustomerRepositoryInterface
    {
        return $this->resolve(CustomerRepositoryInterface::class);
    }

    private function customerId(): int
    {
        return (int)$this->customers()->get('customer@example.com')->getId();
    }
}
