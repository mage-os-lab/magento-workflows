<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * A repaired workflow says which runs still go on, and tries those again that wait after an error
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class OpenRunsTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/apply';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    private int $workflowId;

    private int $retrying;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $this->workflowId = (int) $workflow->getWorkflowId();
        $this->retrying = $this->seedWaiting($this->workflowId, WorkflowExecutionInterface::WAITING_FOR_RETRY);
        $this->seedWaiting($this->workflowId, WorkflowExecutionInterface::WAITING_FOR_TIME);
        $this->seedExecution($this->workflowId, $workflow->getDefinition(), 1, 1, status: 'complete');
        $this->om()->get(WorkflowLifecycle::class)->saveDraft($this->workflowId, ['name' => 'Repaired']);
    }

    /**
     * @inheritDoc
     */
    public function testAclHasAccess()
    {
        self::assertTrue($this->post('workflow/apply')['ok']);
    }

    public function testApplyingSaysWhichRunsGoOn(): void
    {
        $answer = $this->post('workflow/apply');

        self::assertSame(['Repaired', 2], [$answer['workflow']['name'], $answer['workflow']['version']]);
        self::assertSame(['going' => 1, 'retrying' => 1, 'failed' => 0], $answer['openRuns']);
    }

    public function testTurningOffSaysWhichRunsGoOn(): void
    {
        $answer = $this->post('workflow/toggle', ['enabled' => 0]);

        self::assertSame(0, $answer['workflow']['status']);
        self::assertSame(['going' => 1, 'retrying' => 1, 'failed' => 0], $answer['openRuns']);
    }

    public function testTriesRunsAgainWithTheLiveVersion(): void
    {
        $this->om()->get(WorkflowLifecycle::class)->apply($this->workflowId);

        self::assertSame(
            ['ok' => true, 'started' => 1, 'message' => '1 run is tried again now.'],
            $this->post('execution/retryNow')
        );
        $execution = $this->reloadExecution($this->retrying);
        self::assertSame(['pending', 2], [$execution->getStatus(), $execution->getWorkflowVersion()]);
    }

    public function testFailedRunsCanBeTriedAgainAfterARepair(): void
    {
        $execution = $this->reloadExecution($this->retrying);
        $execution->setStatus(WorkflowExecutionInterface::STATUS_FAILED);
        $execution->setWaitingFor(null);
        $this->om()->get(WorkflowExecutionRepositoryInterface::class)->save($execution);

        self::assertSame(
            ['going' => 1, 'retrying' => 0, 'failed' => 1],
            $this->post('workflow/apply')['openRuns']
        );
    }

    private function seedWaiting(int $workflowId, string $for): int
    {
        $execution = $this->seedExecution($workflowId, $this->reloadWorkflow($workflowId)->getDefinition(), 1, 1);
        $execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING);
        $execution->setCurrentStep('s');
        $execution->setWaitingFor($for);
        $this->om()->get(WorkflowExecutionRepositoryInterface::class)->save($execution);

        return (int) $execution->getExecutionId();
    }

    /**
     * @param string $path
     * @param array<string, int> $params
     * @return array<string, mixed>
     */
    private function post(string $path, array $params = []): array
    {
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue($params + ['workflow_id' => $this->workflowId]);
        $this->dispatch('backend/mageos_workflows/' . $path);

        return json_decode((string) $this->getResponse()->getBody(), true);
    }
}
