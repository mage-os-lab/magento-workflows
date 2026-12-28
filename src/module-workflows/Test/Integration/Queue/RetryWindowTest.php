<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Queue;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\ExtendedRetryInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class RetryWindowTest extends TestCase
{
    use WorkflowEngineTestTrait;

    /**
     * A database that is gone for a moment is no reason to give up after a few of the 24 hours
     */
    public function testAnExceptionLateInTheDayWaitsForTheNextAttempt(): void
    {
        $action = new class implements ActionInterface, ExtendedRetryInterface {
            public int $calls = 0;

            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return match (++$this->calls) {
                    5 => throw new \RuntimeException('Lost connection'),
                    6 => ActionResult::success([]),
                    default => ActionResult::failure('Service unavailable', true),
                };
            }
        };
        $this->seedOrder(125);
        $definition = ['schema' => 5, 'entry' => 'send', 'steps' => ['send' => [
            'type' => 'action',
            'action' => 'order.add_comment',
            'config' => ['comment' => 'x', ExtendedRetryInterface::RETRY_WINDOW => ExtendedRetryInterface::RETRY_DAY],
        ]]];
        $id = (int) $this->seedExecution(
            $this->insertWorkflowRow(['definition' => $definition]),
            json_encode($definition, JSON_THROW_ON_ERROR),
            125,
            1
        )->getExecutionId();
        $executor = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['order.add_comment' => $action]),
        ]);
        $consumer = [
            'executor' => $executor,
            'retryLater' => $this->om()->create(RetryLater::class, ['executor' => $executor]),
        ];

        $this->om()->create(ExecuteConsumer::class, $consumer)->process((string) $id);
        for ($attempt = 2; $attempt <= 6; $attempt++) {
            self::assertSame(WorkflowExecutionInterface::STATUS_WAITING, $this->reloadExecution($id)->getStatus());
            $this->endWait($id);
            $this->om()->create(ResumeConsumer::class, $consumer)->process((string) $id);
        }

        self::assertSame(6, $action->calls);
        self::assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->reloadExecution($id)->getStatus());
    }
}
