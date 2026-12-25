<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\DataObject;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\SendEmail;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderMailer;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class SendEmailTest extends TestCase
{
    private FakeOrderMailer $mailer;

    public function setUp(): void
    {
        $this->mailer = new FakeOrderMailer();
    }

    public function testSendsTheConfirmationOnce(): void
    {
        $action = $this->action(new FakeOrder());

        $first = $action->execute($this->ctx(), []);
        $again = $action->execute($this->ctx(), []);

        $this->assertSame(['email_type' => 'order_confirmation', 'to' => 'jane@example.com'], $first->getOutput());
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(['confirmation'], $this->mailer->sent);
    }

    public function testSendsTheDocumentThatStartedTheWorkflowOrTheLatestOne(): void
    {
        $order = new FakeOrder();
        $order->invoices = [9 => new DataObject(['id' => 9]), 7 => new DataObject(['id' => 7])];

        $this->action($order)->execute($this->ctx(), ['email_type' => 'invoice']);
        $this->action($order)->execute(
            $this->ctx(['invoice' => ['entity_id' => '7']]),
            ['email_type' => 'invoice']
        );

        $this->assertSame([$order->invoices[9], $order->invoices[7]], $this->mailer->sent);
    }

    public function testSendsTheLatestVisibleCommentWithoutMarkers(): void
    {
        $order = new FakeOrder();
        $order->addCommentToStatusHistory('Old', false, true);
        $order->addCommentToStatusHistory('Packed <!-- mageos-workflows:abc -->', false, true);
        $order->addCommentToStatusHistory('Internal');

        $this->action($order)->execute($this->ctx(), ['email_type' => 'comment']);

        $this->assertSame(['Packed'], $this->mailer->sent);
    }

    public function testWithoutAnythingToSendTheStepIsSkipped(): void
    {
        foreach (['invoice', 'shipment', 'creditmemo', 'comment'] as $type) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action(new FakeOrder())->$method($this->ctx(), ['email_type' => $type]);
                $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus(), $type);
            }
        }
    }

    public function testNobodyGetsAConfirmationForACanceledOrder(): void
    {
        $canceled = $this->action(new FakeOrder(['state' => 'canceled', 'status' => 'canceled']));

        $this->assertStringContainsString('is canceled', (string)$canceled->execute($this->ctx(), [])->getError());
        $this->assertSame([], $this->mailer->sent);
    }

    public function testASwitchedOffEmailIsNotRetried(): void
    {
        $this->mailer->switchedOff = ['order'];

        $result = $this->action(new FakeOrder())->execute($this->ctx(), []);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('switched off', (string)$result->getError());
    }

    public function testAMailServerProblemIsRetried(): void
    {
        $action = $this->action(new FakeOrder());
        $this->mailer->works = false;
        $this->assertTrue($action->execute($this->ctx(), [])->isRetryable());

        $this->mailer->works = true;
        $this->assertTrue($action->execute($this->ctx(), [])->isSuccess());
        $this->assertCount(1, $this->mailer->sent);
    }

    public function testAnUnknownEmailFails(): void
    {
        $result = $this->action(new FakeOrder())->execute($this->ctx(), ['email_type' => 'nope']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }

    private function action(FakeOrder $order): SendEmail
    {
        return new SendEmail(new FakeOrderRepository($order), $this->mailer, new FakeOnceGuard());
    }
}
