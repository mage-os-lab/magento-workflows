<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Unit\Action\Customer;

use Magento\Newsletter\Model\Subscriber;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsNewsletter\Action\Customer\Newsletter;
use MageOS\WorkflowsNewsletter\Test\Unit\Stub\FakeSubscriptions;
use PHPUnit\Framework\TestCase;

class NewsletterTest extends TestCase
{
    public function testSubscribesOnceInTheStoreOfTheWorkflow(): void
    {
        $subscriptions = new FakeSubscriptions();

        $first = $this->runAction($subscriptions, 'subscribe', 3);
        $again = $this->runAction($subscriptions, 'subscribe', 3);

        $this->assertSame(
            ['action' => 'subscribe', 'subscriber_status' => 1, 'status' => 'Subscribed'],
            $first->getOutput()
        );
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(['subscribe in store 3'], $subscriptions->log);
    }

    public function testNobodyIsAskedToConfirmTwice(): void
    {
        $subscriptions = new FakeSubscriptions(0, Subscriber::STATUS_NOT_ACTIVE);

        $this->assertSame('Not Active', $this->runAction($subscriptions, 'subscribe', 0)->getOutput()['status']);
        $again = $this->runAction($subscriptions, 'subscribe', 0);

        $this->assertStringContainsString('asked to confirm', $again->getOutput()['reason']);
        $this->assertSame(['subscribe in store 5'], $subscriptions->log);
    }

    public function testUnsubscribesSubscribedAndWaitingCustomers(): void
    {
        $statuses = [
            Subscriber::STATUS_SUBSCRIBED,
            Subscriber::STATUS_NOT_ACTIVE,
            Subscriber::STATUS_UNCONFIRMED,
        ];
        foreach ($statuses as $status) {
            $subscriptions = new FakeSubscriptions($status);
            $this->assertTrue($this->runAction($subscriptions, 'unsubscribe')->isSuccess());
            $this->assertSame(['unsubscribe'], $subscriptions->log);
        }
        foreach ([0, Subscriber::STATUS_UNSUBSCRIBED] as $status) {
            $subscriptions = new FakeSubscriptions($status);
            $result = $this->runAction($subscriptions, 'unsubscribe');
            $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        }
    }

    /**
     * Workflows can also come from an API or a file. This one must not end as "unsubscribe".
     */
    public function testSpacesDoNotTurnSubscribeIntoUnsubscribe(): void
    {
        $subscriptions = new FakeSubscriptions(0);

        $this->assertSame('subscribe', $this->runAction($subscriptions, 'subscribe ')->getOutput()['action']);
        $this->assertSame(['subscribe in store 1'], $subscriptions->log);
    }

    public function testFailures(): void
    {
        $subscriptions = new FakeSubscriptions();
        $this->assertFalse($this->runAction($subscriptions, 'nope')->isRetryable());

        $subscriptions->throw = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($this->runAction($subscriptions, 'subscribe')->isRetryable());
    }

    public function testSaysThatTheCustomerIsGone(): void
    {
        $this->expectException(MissingRecordException::class);
        (new Newsletter(new FakeCustomerRepository(), new FakeSubscriptions()))
            ->execute($this->ctx(1), ['action' => 'subscribe']);
    }

    public function testSimulatingChangesNothing(): void
    {
        $subscriptions = new FakeSubscriptions();

        $this->assertTrue($this->runAction($subscriptions, 'subscribe', 1, 'simulate')->isSuccess());
        $this->assertSame([], $subscriptions->log);
    }

    private function runAction(
        FakeSubscriptions $subscriptions,
        string $action,
        int $storeId = 1,
        string $method = 'execute'
    ): ActionResultInterface {
        return (new Newsletter(new FakeCustomerRepository(new FakeCustomerData()), $subscriptions))
            ->$method($this->ctx($storeId), ['action' => $action]);
    }

    private function ctx(int $storeId): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7, storeId: $storeId));
    }
}
