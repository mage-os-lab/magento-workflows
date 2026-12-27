<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\WorkflowsCanvas\Block\Adminhtml\Canvas\Mount;

/**
 * The canvas "Data" surface — the bootstrap payload the React editor mounts
 * from. The read-only viewer page (mageos_workflows_canvas/canvas/view, gated
 * ::view) renders the mount block, which serializes the definition + metadata
 * (actions, triggers, secrets, grants, endpoints, approvalsAvailable, the
 * loaded workflow) into a single data-config attribute. This asserts the
 * payload SHAPE (keys, not exact strings) and that the loaded workflow's
 * definition round-trips decoded-equal. ACL has-access / no-access come from
 * AbstractBackendController via $uri/$resource.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class DataControllerTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows_canvas/canvas/view';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    public function testViewerPageRendersTheCanvasMountRoot(): void
    {
        $this->dispatch($this->uri);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString(
            'mageos-workflows-canvas-root',
            (string) $this->getResponse()->getBody(),
            'The viewer page must mount the canvas root (layout handle wired)'
        );
    }

    public function testMountPayloadExposesEditorContract(): void
    {
        $config = $this->buildMountConfig(0);

        // Metadata every mount needs, regardless of whether a workflow loaded.
        foreach (['knownSchemaVersion', 'grants', 'endpoints', 'formKey', 'actions', 'actionsMeta', 'triggers', 'secrets', 'approvalsAvailable'] as $key) {
            $this->assertArrayHasKey($key, $config, "The mount payload must expose '$key'");
        }
        $this->assertSame(Definition::SCHEMA_VERSION, $config['knownSchemaVersion']);
        $this->assertArrayHasKey('manage', $config['grants']);
        $this->assertArrayHasKey('dryRun', $config['grants']);
        foreach (['executionSteps', 'options', 'variables', 'conditionMeta', 'saveJson', 'apply', 'toggle', 'test'] as $endpoint) {
            $this->assertArrayHasKey($endpoint, $config['endpoints'], "The mount payload must expose the '$endpoint' endpoint");
        }
        $this->assertStringContainsString('mageos_workflows/workflow/saveJson', (string) $config['endpoints']['saveJson']);
        $this->assertIsBool($config['approvalsAvailable']);
        // With no workflow_id, a manage-granted admin gets the blank-workflow
        // bootstrap (canvas-first creation): id 0, empty definition, and the
        // workflowOptions catalogue the settings panel renders from.
        $this->assertIsArray($config['workflow']);
        $this->assertSame(0, $config['workflow']['id']);
        $this->assertSame(Definition::SCHEMA_VERSION, $config['workflow']['definition']['schema']);
        $this->assertSame([], $config['workflow']['definition']['steps']);
        $this->assertNull($config['workflow']['definition']['entry']);
        $this->assertArrayHasKey('workflowOptions', $config);
        $this->assertSame(['entityTypes', 'websites'], array_keys($config['workflowOptions']));
        $this->assertNotEmpty($config['workflowOptions']['entityTypes']);
    }

    /**
     * @magentoDataFixture MageOS_WorkflowsCanvas::Test/Integration/_files/workflow_canvas.php
     */
    public function testMountPayloadLoadsWorkflowDefinitionDecodedEqual(): void
    {
        $workflow = $this->fixtureWorkflow();
        $config = $this->buildMountConfig((int) $workflow->getWorkflowId());

        $this->assertIsArray($config['workflow'], 'A workflow_id loads the workflow into the mount payload');
        $this->assertSame((int) $workflow->getWorkflowId(), $config['workflow']['id']);
        $this->assertSame('Canvas mount fixture', $config['workflow']['name']);
        $this->assertSame('sales_order', $config['workflow']['entityType']);

        // Everything stays as it is stored, only the format is the one the editor writes
        $stored = json_decode((string) $workflow->getDefinition(), true);
        $this->assertSame(['schema' => Definition::SCHEMA_VERSION] + $stored, $config['workflow']['definition']);
    }

    /**
     * @magentoDataFixture MageOS_WorkflowsCanvas::Test/Integration/_files/workflow_canvas.php
     */
    public function testWhatIsWrongIsSaidWhenAWorkflowIsOpened(): void
    {
        $workflow = $this->fixtureWorkflow();
        $workflow->setDefinition((string) json_encode(['schema' => Definition::SCHEMA_VERSION, 'entry' => 's1', 'steps' => [
            's1' => ['type' => 'action', 'action' => 'product.set_status', 'config' => ['status' => '9'], 'next' => null],
        ]]));
        $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
        $this->_objectManager->get(WorkflowRepositoryInterface::class)->save($workflow);

        $messages = $this->buildMountConfig((int) $workflow->getWorkflowId())['messages'];
        $message = array_column($messages, null, 'code')['CHOICE_MISSING'];

        $this->assertSame('s1', $message['step_key']);
        $this->assertSame(['severity', 'code', 'message', 'step_key', 'edge', 'field'], array_keys($message));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     * @magentoDataFixture MageOS_WorkflowsCanvas::Test/Integration/_files/workflow_canvas.php
     */
    public function testARunSaysWhichOrderItIsAboutAndLeadsBackToItsPage(): void
    {
        $workflow = $this->fixtureWorkflow();
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert($resource->getTableName('mageos_workflow_execution'), [
            'uuid' => 'aaaaaaaa-0000-0000-0000-000000000035',
            'workflow_id' => (int) $workflow->getWorkflowId(),
            'workflow_version' => 1,
            'definition_snapshot' => $workflow->getDefinition(),
            'entity_type' => 'sales_order',
            'entity_id' => (int) $order->getId(),
            'store_id' => 1,
            'status' => 'complete',
            'trigger_type' => 'event',
            'mode' => 'live',
            'context' => '{}',
        ]);
        $id = (int) $resource->getConnection()->lastInsertId();

        $config = $this->buildMountConfig(0, ['execution_id' => (string) $id]);

        $this->assertSame($id, $config['run']['id']);
        $this->assertStringContainsString('100000001', $config['run']['record']['label']);
        $this->assertStringContainsString('sales/order/view/order_id/' . $order->getId(), $config['run']['record']['url']);
        $this->assertStringContainsString('execution/view/execution_id/' . $id, $config['endpoints']['runDetails']);
    }

    public function testTheRunOfADeletedWorkflowIsNotOpenedAsANewWorkflow(): void
    {
        $this->assertNull($this->buildMountConfig(0, ['execution_id' => '99999'])['workflow']);
    }

    /**
     * Build and decode the mount block's config JSON for a given workflow_id.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function buildMountConfig(int $workflowId, array $params = []): array
    {
        $this->getRequest()->setParams($params + ['workflow_id' => (string) $workflowId]);
        /** @var Mount $block */
        $block = $this->_objectManager->create(Mount::class);
        $decoded = json_decode($block->getConfigJson(), true);
        $this->assertIsArray($decoded, 'The mount config must be valid JSON');
        return $decoded;
    }

    private function fixtureWorkflow(): WorkflowInterface
    {
        $searchCriteria = $this->_objectManager->create(SearchCriteriaBuilder::class)
            ->addFilter('name', 'Canvas mount fixture')
            ->create();
        $items = $this->_objectManager->get(WorkflowRepositoryInterface::class)
            ->getList($searchCriteria)
            ->getItems();
        $this->assertNotEmpty($items, 'The canvas fixture workflow must be present');
        return array_values($items)[0];
    }
}
