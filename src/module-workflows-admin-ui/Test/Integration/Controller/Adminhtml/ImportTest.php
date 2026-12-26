<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Data\Form\FormKey;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Editor\EditorConfigPool;
use MageOS\Workflows\Model\Import\WorkflowExporter;
use MageOS\Workflows\Model\Import\WorkflowImporter;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\DefinitionPreview;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What "Save as file" writes, "Open a file" reads
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ImportTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/import';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testASavedFileMakesTheSameWorkflowWhichIsOff(): void
    {
        $workflow = $this->createWorkflow([
            'name' => 'Reviews 100%',
            'status' => WorkflowInterface::STATUS_DISABLED,
            'definition' => ['schema' => 1, 'entry' => 'mail', 'steps' => [
                'mail' => ['type' => 'action', 'action' => 'notify.email', 'config' => [
                    'to' => 'ben@friend.example', 'subject' => 'Hello', 'body' => 'A review came in',
                ], 'next' => 'coupon'],
                'coupon' => ['type' => 'action', 'action' => 'marketing.generate_coupon', 'config' => [
                    'rule_id' => '987654',
                ], 'next' => null],
            ]],
        ]);
        $file = $this->_objectManager->get(WorkflowExporter::class)->toJson($workflow);

        $answer = $this->post(['workflow' => $file]);

        self::assertTrue($answer['ok']);
        self::assertStringContainsString('/workflow_id/' . $answer['workflow_id'], $answer['url']);
        $copy = $this->_objectManager->get(WorkflowRepositoryInterface::class)->getById($answer['workflow_id']);
        self::assertSame(['Reviews 100% (2)', WorkflowInterface::STATUS_DISABLED], [$copy->getName(), $copy->getStatus()]);

        $fields = $this->_objectManager->get(WorkflowLifecycle::class)->getEditableFields($copy);
        $steps = json_decode($fields['definition'], true)['steps'];
        self::assertSame($workflow->getTriggerRef(), $fields['trigger_ref']);
        self::assertSame('ben@friend.example', $steps['mail']['config']['to']);
        self::assertSame('', $steps['coupon']['config']['rule_id']);
        self::assertCount(2, $answer['messages']);

        // The editor opens next and shows the same, once
        $this->getRequest()->setParam('workflow_id', $answer['workflow_id']);
        $config = $this->_objectManager->get(EditorConfigPool::class);
        self::assertSame($answer['messages'], $config->extend([])['todo']);
        self::assertArrayNotHasKey('todo', $config->extend([]));

        // The form of shops without the editor names the steps, too
        $summary = $this->_objectManager->create(DefinitionPreview::class)->getInitialResult();
        self::assertStringContainsString('Create Coupon Code', (string) $summary?->getPlainLanguage());
    }

    #[DataProvider('otherFiles')]
    public function testRefusesOtherFiles(string $file): void
    {
        $answer = $this->post(['workflow' => $file]);

        self::assertSame(400, $this->getResponse()->getHttpResponseCode());
        self::assertStringContainsString('This file is not a workflow.', $answer['error']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherFiles(): array
    {
        return [
            'text' => ['Hello'],
            'another format' => ['{"format": "something/1", "definition": {"steps": {}}}'],
            'no steps' => ['{"format": "mageos-workflow-export/1", "definition": {"steps": "x"}}'],
            'a step that is none' => ['{"format": "mageos-workflow-export/1", "definition": {"steps": {"a": "x"}}}'],
        ];
    }

    public function testAnUnfinishedWorkflowWithoutANameCanBeOpened(): void
    {
        $answer = $this->post(['workflow' => (string) json_encode([
            'format' => WorkflowImporter::FORMAT,
            'definition' => ['schema' => 5, 'entry' => 'a', 'steps' => ['a' => ['type' => 'wait', 'config' => []]]],
        ])]);

        self::assertTrue($answer['ok']);
        self::assertSame(
            'Workflow from a file',
            $this->_objectManager->get(WorkflowRepositoryInterface::class)->getById($answer['workflow_id'])->getName()
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function post(array $data): array
    {
        $data['form_key'] = $this->_objectManager->get(FormKey::class)->getFormKey();
        $this->getRequest()->setMethod('POST')->setPostValue($data);
        $this->dispatch($this->uri);

        return json_decode($this->getResponse()->getBody(), true);
    }
}
