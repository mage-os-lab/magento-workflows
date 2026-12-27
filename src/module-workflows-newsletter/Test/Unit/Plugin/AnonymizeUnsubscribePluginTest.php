<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Unit\Plugin;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\Anonymize;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsNewsletter\Plugin\AnonymizeUnsubscribePlugin;
use MageOS\WorkflowsNewsletter\Test\Unit\Stub\FakeSubscriptions;
use PHPUnit\Framework\TestCase;

class AnonymizeUnsubscribePluginTest extends TestCase
{
    private FakeSubscriptions $subscriptions;

    public function setUp(): void
    {
        $this->subscriptions = new FakeSubscriptions(1);
    }

    public function testEndsTheSubscriptionsBeforeTheEmailIsGone(): void
    {
        $result = $this->anonymize(['confirm' => '1'], ActionResult::success(['email' => 'x']));

        $this->assertSame(['forget anonymized+7@invalid.example', 'anonymize'], $this->subscriptions->log);
        $this->assertSame(['email' => 'x', 'unsubscribed' => true], $result->getOutput());
    }

    public function testNothingHappensWithoutConfirmationOrCustomer(): void
    {
        $refused = ActionResult::failure('Nothing was removed');

        $this->assertSame($refused, $this->anonymize([], $refused));
        $this->assertSame($refused, $this->anonymize(['confirm' => '1'], $refused, new FakeCustomerRepository()));
        $this->assertSame(['anonymize', 'anonymize'], $this->subscriptions->log);
    }

    public function testTheCustomerIsKeptWhenTheSubscriptionCannotBeEnded(): void
    {
        $this->subscriptions->throw = new \RuntimeException('Lock wait timeout');

        $result = $this->anonymize(['confirm' => '1'], ActionResult::success());

        $this->assertTrue($result->isRetryable());
        $this->assertSame([], $this->subscriptions->log);
    }

    public function testSkippedAndFailedResultsStayAsTheyAre(): void
    {
        foreach ([ActionResult::skipped('Already done'), ActionResult::failure('Deadlock', true)] as $result) {
            $this->assertSame($result, $this->anonymize(['confirm' => '1'], $result));
        }
    }

    private function anonymize(
        array $config,
        ActionResultInterface $result,
        ?FakeCustomerRepository $repository = null
    ): ActionResultInterface {
        $repository ??= new FakeCustomerRepository(new FakeCustomerData());
        $action = new class extends Anonymize {
            public function __construct()
            {
            }
        };
        return (new AnonymizeUnsubscribePlugin($repository, $this->subscriptions))->aroundExecute(
            $action,
            function () use ($result): ActionResultInterface {
                $this->subscriptions->log[] = 'anonymize';
                return $result;
            },
            new ExecutionContext(new WorkflowExecutionStub(entityId: 7)),
            $config
        );
    }
}
