<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Order;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsSales\Action\Order\ClearFraud;
use MageOS\WorkflowsSales\Action\Order\FlagFraud;

/**
 * @magentoDbIsolation enabled
 */
class FraudTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testFlaggingHoldsTheOrderAndClearingBringsItBack(): void
    {
        $order = Bootstrap::getObjectManager()->create(Order::class)->loadByIncrementId('100000001');
        $before = [$order->getState(), $order->getStatus()];
        $ctx = $this->buildContext((int)$order->getId(), (int)$order->getStoreId());

        $this->assertTrue($this->resolve(FlagFraud::class)->execute($ctx, ['reason' => 'Odd address'])->isSuccess());
        $this->assertSame([Order::STATE_HOLDED, Order::STATUS_FRAUD], $this->current((int)$order->getId()));
        $this->assertSame(
            ActionResultInterface::STATUS_SKIPPED,
            $this->resolve(FlagFraud::class)->execute($ctx, [])->getStatus()
        );

        $this->assertTrue($this->resolve(ClearFraud::class)->execute($ctx, [])->isSuccess());
        $this->assertSame($before, $this->current((int)$order->getId()));
    }

    private function current(int $orderId): array
    {
        $order = $this->resolve(OrderRepositoryInterface::class)->get($orderId);
        return [$order->getState(), $order->getStatus()];
    }
}
