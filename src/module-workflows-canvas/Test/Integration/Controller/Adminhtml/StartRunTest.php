<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\Data\WorkflowInterfaceFactory;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;

/**
 * "Run now" in the editor
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class StartRunTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows_canvas/run/start';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manual_run';

    /**
     * @var string
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    public function testStartsARunAndSaysWhereItIsShown(): void
    {
        $answer = $this->start(WorkflowInterface::STATUS_ENABLED);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertTrue($answer['ok']);
        $this->assertStringContainsString('execution/view/execution_id/' . $answer['run']['id'], $answer['run']['url']);
        $run = $this->_objectManager->get(WorkflowExecutionRepositoryInterface::class)->getById($answer['run']['id']);
        $this->assertSame('manual', $run->getTriggerType());
    }

    /**
     * @magentoDataFixture Magento/Review/_files/product_review_with_rating.php
     */
    public function testARunForAReviewKnowsItsStars(): void
    {
        $answer = $this->startForReview(static fn (array $values): array => $values);

        $run = $this->_objectManager->get(WorkflowExecutionRepositoryInterface::class)->getById($answer['run']['id']);
        $this->assertStringContainsString('"rating":2', str_replace(' ', '', (string) $run->getContext()));
    }

    /**
     * @magentoDataFixture Magento/Review/_files/product_review_with_rating.php
     */
    public function testNobodyRunsAWorkflowWithValuesOfTheirOwn(): void
    {
        $answer = $this->startForReview(static fn (array $values): array => ['rating' => 5] + $values);

        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString('choose it again', $answer['error']);
    }

    public function testStartsOnlyForRecordsSomebodyMaySee(): void
    {
        $this->_objectManager->get(AclBuilder::class)->getAcl()
            ->deny(Bootstrap::ADMIN_ROLE_ID, 'Magento_Catalog::products');
        $answer = $this->start(WorkflowInterface::STATUS_ENABLED, 'catalog_product');

        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString('permission to see these records', $answer['error']);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change to what the search offered
     * @return array<string, mixed>
     */
    private function startForReview(callable $change): array
    {
        $workflowId = $this->createWorkflow(
            WorkflowInterface::STATUS_ENABLED,
            'catalog_product',
            'catalog.product.review_submitted'
        );
        $this->_objectManager->get(ResourceConnection::class)->getConnection()
            ->update('rating_option_vote', ['value' => 2]);
        [$review] = $this->_objectManager->get(TriggerRecordsPool::class)
            ->search('catalog_product', 'catalog.product.review_submitted', '');
        $this->getRequest()->setMethod(HttpRequest::METHOD_POST)->setPostValue([
            'workflow_id' => $workflowId,
            'entity_id' => $review['id'],
            'payload' => json_encode($change($review['payload'])),
        ]);
        $this->dispatch($this->uri);

        return json_decode((string) $this->getResponse()->getBody(), true);
    }

    public function testARunCanBeCanceledWhereItWasStarted(): void
    {
        $id = $this->_objectManager->get(RunControl::class)->start(
            $this->createWorkflow(WorkflowInterface::STATUS_ENABLED),
            null
        );

        $this->getRequest()->setMethod(HttpRequest::METHOD_POST)->setPostValue(['execution_id' => $id]);
        $this->dispatch('backend/mageos_workflows_canvas/run/cancel');

        $this->assertSame('{"ok":true}', (string) $this->getResponse()->getBody());
        $run = $this->_objectManager->create(WorkflowExecutionRepositoryInterface::class)->getById($id);
        $this->assertSame(WorkflowExecutionInterface::STATUS_CANCELLED, $run->getStatus());
    }

    public function testAWorkflowThatIsOffSaysSo(): void
    {
        $answer = $this->start(WorkflowInterface::STATUS_DISABLED);

        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertSame('"Note" is off. Turn it on first.', $answer['error']);
    }

    /**
     * @return array<string, mixed>
     */
    private function start(int $status, string $entityType = 'none'): array
    {
        $workflowId = $this->createWorkflow($status, $entityType);

        $this->getRequest()->setMethod(HttpRequest::METHOD_POST)->setPostValue(['workflow_id' => $workflowId]);
        $this->dispatch($this->uri);

        return json_decode((string) $this->getResponse()->getBody(), true);
    }

    private function createWorkflow(int $status, string $entityType = 'none', string $event = ''): int
    {
        $workflow = $this->_objectManager->get(WorkflowInterfaceFactory::class)->create();
        $workflow->setName('Note');
        $workflow->setEntityType($entityType);
        $workflow->setTriggerType(
            $event === '' ? WorkflowInterface::TRIGGER_TYPE_MANUAL : WorkflowInterface::TRIGGER_TYPE_EVENT
        );
        $workflow->setTriggerRef($event);
        $workflow->setStatus($status);
        $workflow->setDefinition((string) json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null]],
        ]));

        return (int) $this->_objectManager->get(WorkflowRepositoryInterface::class)->save($workflow)->getWorkflowId();
    }

    /**
     * Without a workflow there is nothing to start, but the permission is enough
     */
    public function testAclHasAccess()
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_POST);
        $this->dispatch($this->uri);
        $this->assertSame(404, $this->getResponse()->getHttpResponseCode());
    }
}
