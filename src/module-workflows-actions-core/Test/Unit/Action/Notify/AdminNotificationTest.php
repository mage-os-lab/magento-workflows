<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify;

use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Notification\NotifierList;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsActionsCore\Action\Notify\AdminNotification;
use PHPUnit\Framework\TestCase;

class AdminNotificationTest extends TestCase
{
    private NotifierInterface $notifier;

    public function setUp(): void
    {
        $this->notifier = new class implements NotifierInterface {
            /** @var array<int, array{0: string, 1: string, 2: string}> */
            public array $added = [];

            public function add($severity, $title, $description, $url = '', $isInternal = true)
            {
                return $this;
            }

            public function addCritical($title, $description, $url = '', $isInternal = true)
            {
                return $this;
            }

            public function addMajor($title, $description, $url = '', $isInternal = true)
            {
                return $this;
            }

            public function addMinor($title, $description, $url = '', $isInternal = true)
            {
                return $this;
            }

            public function addNotice($title, $description, $url = '', $isInternal = true)
            {
                $this->added[] = [$title, $description, $url];
                return $this;
            }

            public function remove($notificationId)
            {
                return $this;
            }

            public function markAsRead($notificationId)
            {
                return $this;
            }
        };
    }

    public function testAddsTheNotification(): void
    {
        $result = $this->action()->execute($this->context(), ['title' => ' Check stock ', 'description' => 'SKU 1']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['title' => 'Check stock'], $result->getOutput());
        $this->assertSame([['Check stock', 'SKU 1', 'https://shop.test/run/5']], $this->notifier->added);
    }

    public function testLinksToTheRecord(): void
    {
        $execution = new WorkflowExecutionStub();
        $execution->setEntityId(9);
        $context = new ExecutionContext($execution, [], [], ['entity_type' => 'sales_order']);
        $this->action()->execute($context, ['title' => 'Order']);
        $context->enterItem(0, ['record_type' => 'catalog_product', 'entity_id' => '4']);
        $this->action()->execute($context, ['title' => 'Product']);
        $context->enterItem(1, ['sku' => 'A']);
        $this->action()->execute($context, ['title' => 'No record']);

        $this->assertSame([
            ['Order', '', 'https://shop.test/admin/sales/order/view/order_id/9'],
            ['Product', '', 'https://shop.test/admin/catalog/product/edit/id/4'],
            ['No record', '', 'https://shop.test/admin/sales/order/view/order_id/9'],
        ], $this->notifier->added);
    }

    public function testATestAddsNothing(): void
    {
        $result = $this->action()->simulate($this->context(), ['title' => 'Check stock']);

        $this->assertSame('Add the admin notification "Check stock"', $result->getOutput()['would']);
        $this->assertSame([], $this->notifier->added);
    }

    public function testFailsWithoutATitle(): void
    {
        $this->assertTrue($this->action()->execute($this->context(), ['title' => ' '])->isFailure());
        $this->assertSame([], $this->notifier->added);
    }

    public function testFailsWhenTheShopHasNoInbox(): void
    {
        $result = $this->action(false)->execute($this->context(), ['title' => 'Check stock']);

        $this->assertStringContainsString('Magento_AdminNotification', (string)$result->getError());
        $this->assertSame([], $this->notifier->added);
    }

    private function context(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(), [], [], ['run_url' => 'https://shop.test/run/5']);
    }

    private function action(bool $hasInbox = true): AdminNotification
    {
        return new AdminNotification($this->notifier, new class($hasInbox ? [$this->notifier] : []) extends NotifierList {
            /**
             * @param NotifierInterface[] $list
             */
            public function __construct(private readonly array $list)
            {
            }

            public function asArray()
            {
                return $this->list;
            }
        }, new RecordUrls(new StubBackendUrl()));
    }
}
