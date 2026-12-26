<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Message\MessageInterface;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * Canceling says what happened, also when there was nothing left to cancel
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class MassCancelTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/execution/massCancel';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manual_run';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    /**
     * @inheritDoc
     */
    public function testAclHasAccess()
    {
        $failed = $this->seedRun(WorkflowExecutionInterface::STATUS_FAILED);
        $this->cancel([$failed]);

        $this->assertMessages([], MessageInterface::TYPE_SUCCESS);
        $this->assertMessages(
            ['This run has already ended, so there was nothing to cancel.'],
            MessageInterface::TYPE_NOTICE
        );
        self::assertSame('failed', $this->reloadExecution($failed)->getStatus());
    }

    public function testCountsBothKinds(): void
    {
        $waiting = $this->seedRun(WorkflowExecutionInterface::STATUS_WAITING);
        $this->cancel([$waiting, $this->seedRun(WorkflowExecutionInterface::STATUS_COMPLETE)]);

        $this->assertMessages(['1 run canceled.'], MessageInterface::TYPE_SUCCESS);
        $this->assertMessages(['1 run had already ended.'], MessageInterface::TYPE_NOTICE);
        self::assertSame('cancelled', $this->reloadExecution($waiting)->getStatus());
    }

    /**
     * @param string[] $expected
     */
    private function assertMessages(array $expected, string $type): void
    {
        $this->assertSessionMessages(self::equalTo($expected), $type);
    }

    /**
     * @param int[] $executionIds
     */
    private function cancel(array $executionIds): void
    {
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue([
            'namespace' => 'mageos_workflow_executions_listing',
            'selected' => $executionIds,
        ]);
        $this->dispatch($this->uri);
    }

    private function seedRun(string $status): int
    {
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);
        $execution->setStatus($status);
        $this->om()->get(WorkflowExecutionRepositoryInterface::class)->save($execution);

        return (int) $execution->getExecutionId();
    }
}
