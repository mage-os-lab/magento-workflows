<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Order;

use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsSales\Action\Order\SendEmail;

/**
 * @magentoDbIsolation enabled
 * @magentoAppArea frontend
 */
class SendEmailTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Sales/_files/invoice.php
     */
    public function testSendsTheInvoiceOnceAndSkipsAMissingShipment(): void
    {
        $order = $this->fixtureOrder();
        $action = $this->resolve(SendEmail::class);
        $ctx = $this->buildContext((int)$order->getId(), (int)$order->getStoreId(), 's1', uniqid('mail', true));

        $missing = $action->execute($ctx, ['email_type' => 'shipment']);
        $first = $action->execute($ctx, ['email_type' => 'invoice']);
        $second = $action->execute($ctx, ['email_type' => 'invoice']);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $missing->getStatus());
        $this->assertTrue($first->isSuccess(), $first->getError() ?? '');
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $second->getStatus());
        $message = $this->resolve(TransportBuilderMock::class)->getSentMessage();
        $this->assertStringContainsString('Invoice', (string)$message->getSubject());
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/invoice.php
     * @magentoConfigFixture current_store sales_email/invoice/enabled 0
     */
    public function testASwitchedOffEmailFailsForGood(): void
    {
        $order = $this->fixtureOrder();
        $ctx = $this->buildContext((int)$order->getId(), (int)$order->getStoreId(), 's1', uniqid('mail', true));

        $result = $this->resolve(SendEmail::class)->execute($ctx, ['email_type' => 'invoice']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    private function fixtureOrder(): Order
    {
        $order = Bootstrap::getObjectManager()->create(Order::class)->loadByIncrementId('100000001');
        $this->assertNotEmpty($order->getId());
        return $order;
    }
}
