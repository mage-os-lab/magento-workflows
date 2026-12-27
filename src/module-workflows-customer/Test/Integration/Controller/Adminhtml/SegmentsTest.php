<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\ActionMetadataProviderInterface;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsCustomer\Model\Segment\EditorConfig;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SegmentsTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/segments';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testThePreviewContainsOnlyTheCountAndNeverSaves(): void
    {
        $catalog = $this->_objectManager->get(SegmentCatalog::class);
        $before = $catalog->options();
        $this->assertArrayHasKey('segments', $this->_objectManager->get(EditorConfig::class)->getConfig()['endpoints']);
        $answer = $this->ask('preview');
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['count', 'more'], array_keys($answer));
        $this->assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
        $this->assertSame($before, $catalog->options());
    }

    public function testSavingReturnsAReferenceAndDoesNotPutNamesInTheActionCatalog(): void
    {
        $answer = $this->ask('save');
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertContains($answer['code'], array_column($answer['options'], 'value'));
        $this->assertSame('Example segment', $this->_objectManager->get(SegmentCatalog::class)->get($answer['code'])->name);
        $action = $this->actionForm();
        $this->assertStringContainsString('local_only', $action);
        $this->assertStringNotContainsString('Example segment', $action);
        $this->assertStringNotContainsString($answer['code'], $action);
    }

    public function testInvalidConditionsDoNotSave(): void
    {
        $answer = $this->ask('save', ['rules' => []]);
        $this->assertSame(422, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['error'], array_keys($answer));
    }

    public function testCountsNeedTestAccessAsWell(): void
    {
        $this->deny('MageOS_Workflows::dry_run');
        $answer = $this->ask('preview');
        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertArrayNotHasKey('count', $answer);
    }

    /**
     * @dataProvider denied
     */
    #[DataProvider('denied')]
    public function testChoicesAndMembershipRequireBothRecordPermissions(string $permission): void
    {
        $definition = json_encode(['schema' => 5, 'entry' => 'check', 'steps' => [
            'check' => [
                'type' => 'action', 'action' => 'data.customer_segment',
                'config' => ['segment' => 'not-in-shop'], 'next' => null,
            ],
        ]], JSON_THROW_ON_ERROR);
        $execution = $this->_objectManager->create(WorkflowExecution::class)
            ->setContext('{"workflow":{"entity_type":"none"}}')->setDefinitionSnapshot($definition);
        $access = $this->_objectManager->get(RunAccess::class);
        $change = $this->_objectManager->create(WorkflowExecution::class)
            ->setContext('{"workflow":{"entity_type":"customer"}}')
            ->setDefinitionSnapshot('{"trigger_config":{"segment":"not-in-shop"},"steps":[]}');
        $source = $this->_objectManager->get(\MageOS\WorkflowsCustomer\Model\Segment\SegmentStart::class);
        $this->assertTrue($source->canFire('customer.segment_joined'));
        $this->assertTrue($access->isAllowed($change));
        $this->assertTrue($access->isAllowed($execution));
        $this->deny($permission);
        $this->assertFalse($source->canFire('customer.segment_joined'));
        $this->assertFalse($access->isAllowed($change));
        $this->assertFalse($access->isAllowed($execution));
        $result = $this->_objectManager->get(WorkflowValidator::class)->validate(
            new ValidationSubject($definition, entityType: 'customer'),
            new ValidationContext()
        );
        $this->assertContains('ACTION_UNAUTHORIZED', array_map(static fn ($error) => $error->getCode(), $result->getErrors()));
        $this->assertSame([], $this->_objectManager->get(EditorConfig::class)->getConfig());
        $this->assertSame('', $this->actionForm());
        $answer = $this->ask('options');
        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertArrayNotHasKey('options', $answer);
    }

    /** @return array<string,array{string}> */
    public static function denied(): array
    {
        return [
            'orders' => ['Magento_Sales::actions_view'],
            'customers' => ['Magento_Customer::manage'],
        ];
    }

    private function deny(string $permission): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()->deny($this->_auth->getUser()->getRoles(), $permission);
    }

    private function actionForm(): string
    {
        foreach ($this->_objectManager->get(ActionMetadataProviderInterface::class)->getActions() as $action) {
            if ($action->getCode() === 'data.customer_segment') {
                return $action->getConfigForm();
            }
        }
        return '';
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private function ask(string $task, array $fields = []): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'task' => $task,
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'criteria' => json_encode($fields + [
                'websiteId' => 1,
                'name' => 'Example segment',
                'match' => 'all',
                'rules' => [['field' => 'orders', 'operator' => 'gte', 'value' => '1']],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->dispatch($this->uri);
        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }
}
