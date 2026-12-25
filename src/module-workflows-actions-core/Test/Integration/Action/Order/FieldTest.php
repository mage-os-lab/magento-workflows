<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Order;

use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsSales\Action\Order\ClearField;
use MageOS\WorkflowsSales\Action\Order\SetField;

/**
 * @magentoDbIsolation enabled
 */
class FieldTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testSetsAndClearsTheNoteButNoAmounts(): void
    {
        $order = $this->fixtureOrder();
        $total = $order->getGrandTotal();
        $ctx = $this->buildContext((int)$order->getId(), (int)$order->getStoreId());

        $set = $this->resolve(SetField::class);
        $this->assertTrue($set->execute($ctx, ['field' => 'customer_note', 'value' => 'Leave at the door'])->isSuccess());
        $this->assertSame('Leave at the door', $this->fixtureOrder()->getCustomerNote());

        $this->assertTrue($set->execute($ctx, ['field' => 'grand_total', 'value' => '1'])->isFailure());
        $this->assertSame($total, $this->fixtureOrder()->getGrandTotal());

        $clear = $this->resolve(ClearField::class);
        $this->assertTrue($clear->execute($ctx, ['field' => 'customer_note'])->isSuccess());
        $this->assertEmpty($this->fixtureOrder()->getCustomerNote());
    }

    private function fixtureOrder(): Order
    {
        $order = Bootstrap::getObjectManager()->create(Order::class)->loadByIncrementId('100000001');
        $this->assertNotEmpty($order->getId());
        return $order;
    }
}
