<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * What an editor compares its own changes with when somebody else saved in the meantime
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class VersionTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/version';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    private int $workflowId;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->workflowId = (int) $this->createWorkflow(['name' => 'Live', 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]])->getWorkflowId();
        $this->om()->get(WorkflowLifecycle::class)->saveDraft($this->workflowId, ['name' => 'Draft']);
    }

    /**
     * @inheritDoc
     */
    public function testAclHasAccess()
    {
        self::assertSame('Live', $this->fetch(['version' => 1])['name']);
    }

    public function testWithoutAVersionItIsWhatWasSavedLast(): void
    {
        $answer = $this->fetch();
        $state = $this->om()->get(WorkflowLifecycle::class)->getState($this->workflowId);

        self::assertSame(['Draft', 'stop'], [
            $answer['name'],
            json_decode($answer['definition'], true)['steps']['s']['type'],
        ]);
        self::assertSame($state, $answer['workflow']);
        self::assertTrue($state['hasDraft']);
    }

    public function testADeletedWorkflowIsNotFound(): void
    {
        $this->fetch(['workflow_id' => 999999]);

        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
    }

    /**
     * @param array<string, int> $params
     * @return array<string, mixed>
     */
    private function fetch(array $params = []): array
    {
        $this->getRequest()->setParams($params + ['workflow_id' => $this->workflowId]);
        $this->dispatch($this->uri);

        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }
}
