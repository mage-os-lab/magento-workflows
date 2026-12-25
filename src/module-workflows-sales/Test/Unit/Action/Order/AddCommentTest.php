<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\AddComment;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderMailer;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class AddCommentTest extends TestCase
{
    private FakeOrder $order;
    private FakeOrderRepository $repository;
    private FakeOrderMailer $mailer;
    private AddComment $action;

    public function setUp(): void
    {
        $this->order = new FakeOrder();
        $this->repository = new FakeOrderRepository($this->order);
        $this->mailer = new FakeOrderMailer();
        $this->action = new AddComment($this->repository, $this->mailer, new FakeOnceGuard());
    }

    public function testAddsTheCommentOnceForEachStep(): void
    {
        $first = $this->action->execute($this->ctx(), ['comment' => 'Packed']);
        $again = $this->action->execute($this->ctx(), ['comment' => 'Packed']);

        $this->assertSame(['comment_id' => 1, 'is_visible_on_front' => false], $first->getOutput());
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(['Packed'], $this->order->comments, 'customers and APIs read exactly this text');
        $this->assertSame([], $this->mailer->sent);

        $execution = new WorkflowExecutionStub(entityId: 42);
        $execution->setCurrentStep('other');
        $otherStep = new ExecutionContext($execution);
        $this->assertTrue($this->action->execute($otherStep, ['comment' => 'Packed'])->isSuccess());
        $this->assertSame(2, $this->repository->saves);
    }

    public function testEmailsTheComment(): void
    {
        $result = $this->action->execute(
            $this->ctx(),
            ['comment' => 'On its way', 'is_visible_on_front' => '1', 'notify' => '1']
        );

        $this->assertTrue($result->getOutput()['notified']);
        $this->assertSame(['On its way'], $this->mailer->sent);
        $this->assertSame(1, $this->order->histories[0]->getIsCustomerNotified());
        $this->assertTrue($this->order->histories[0]->getIsVisibleOnFront());
    }

    public function testAnEmailProblemDoesNotUndoTheComment(): void
    {
        $this->mailer->works = false;

        $result = $this->action->execute($this->ctx(), ['comment' => 'On its way', 'notify' => '1']);

        $this->assertSame('The comment was added, but the email couldn\'t be sent.', $result->getError());
        $this->assertFalse($result->isRetryable());
        $this->assertFalse($result->getOutput()['notified']);
    }

    public function testOnlyTechnicalProblemsAreRetried(): void
    {
        $this->repository->throwOnSave = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($this->action->execute($this->ctx(), ['comment' => 'a'])->isRetryable());

        $this->repository->throwOnSave = new LocalizedException(new Phrase('Not allowed'));
        $result = $this->action->execute($this->ctx(), ['comment' => 'a']);
        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    public function testMissingCommentFailsAndSimulatingChangesNothing(): void
    {
        $this->assertTrue($this->action->execute($this->ctx(), [])->isFailure());
        $this->assertTrue($this->action->simulate($this->ctx(), ['comment' => 'a', 'notify' => '1'])->isSuccess());
        $this->assertSame([], $this->order->comments);
        $this->assertSame([], $this->mailer->sent);
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }
}
