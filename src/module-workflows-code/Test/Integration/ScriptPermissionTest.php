<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Test\Integration;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Lifecycle\IncompleteWorkflowException;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Template\ParameterEngine;
use MageOS\WorkflowsCode\Model\ScriptAccess;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ScriptPermissionTest extends AbstractBackendController
{
    protected $uri = 'backend/mageos_workflows/data/test';
    protected $resource = 'MageOS_Workflows::dry_run';
    protected $httpMethod = 'POST';

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testTheTestPanelShowsTheCalculatedValueWithoutTheSource(): void
    {
        if (!getenv('WORKFLOWS_TEST_NODE')) {
            self::markTestSkipped('Enable the optional JavaScript runner in this test shop.');
        }
        $order = $this->_objectManager->create(\Magento\Sales\Model\Order::class)->loadByIncrementId('100000001');
        $params = $this->fields() + ['entity_id' => (string) $order->getId()];
        $this->getRequest()->setParams($params)->setMethod('POST')->setPostValue($params);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true);
        self::assertTrue($answer['matched'], json_encode($answer['messages'] ?? []));
        $step = $answer['steps'][0];
        self::assertSame(['result' => 'computed result'], $step['details']['output']);
        self::assertSame([], $step['details']['input']);
        self::assertStringNotContainsString('export default', json_encode($step));
    }

    public function testTestingOtherActionsDoesNotGrantCodeExecution(): void
    {
        $this->denyCode();
        $answer = $this->preview();
        self::assertEmpty($answer['steps']);
        self::assertStringContainsString('permission', json_encode($answer));
        self::assertStringNotContainsString('computed result', json_encode($answer));
    }

    public function testDraftsAlsoRequirePermissionForCode(): void
    {
        $this->denyCode();
        $this->expectException(AuthorizationException::class);
        $this->_objectManager->get(WorkflowLifecycle::class)->saveDraft(null, $this->fields());
    }

    public function testTurningOnAnExistingDraftRechecksTheActionPermission(): void
    {
        $lifecycle = $this->_objectManager->get(WorkflowLifecycle::class);
        $id = $lifecycle->saveDraft(null, $this->fields());
        $this->denyCode();
        try {
            $lifecycle->apply($id, true);
            self::fail('An account without the grant cannot activate the script.');
        } catch (IncompleteWorkflowException $e) {
            $codes = array_map(static fn ($message) => $message->getCode(), $e->getMessages());
            self::assertContains('ACTION_UNAUTHORIZED', $codes);
        }
    }

    public function testTemplateParametersMayNameTheWorkflowButNeverChangeItsProgram(): void
    {
        $parameters = $this->_objectManager->get(ParameterEngine::class);
        $template = ['name' => '%param.label%', 'definition' => json_decode($this->fields()['definition'], true)];
        $fields = [['key' => 'label', 'type' => 'text', 'default' => 'Shipping']];
        self::assertSame('Shipping', $parameters->apply($template, $fields, [])['name']);
        $template['definition']['steps']['js']['config']['code'] = 'export default () => ({ result: "%param.label%" })';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Run Code');
        $parameters->apply($template, $fields, []);
    }

    public function testAnAuthorizedUserCanTestTheSameScript(): void
    {
        if (!getenv('WORKFLOWS_TEST_NODE')) {
            self::markTestSkipped('Enable the optional JavaScript runner in this test shop.');
        }
        $answer = $this->preview();
        self::assertTrue($answer['matched'], json_encode($answer));
        self::assertStringContainsString('computed result', json_encode($answer['steps']));
    }

    public function testTheAssistantCanKeepButCannotReadOrReplaceTheScriptOrFieldMappings(): void
    {
        if (!class_exists(\MageOS\WorkflowsAi\Model\Draft\CurrentWorkflow::class)) {
            self::markTestSkipped('AI drafting is optional.');
        }
        $fields = $this->fields() + ['conditions_serialized' => ''];
        $current = $this->_objectManager->create(
            \MageOS\WorkflowsAi\Model\Draft\CurrentWorkflow::class,
            ['fields' => $fields]
        );
        $answer = $current->describe();
        self::assertSame(['[hidden]', '[hidden]', '[hidden]'], array_values($answer['steps']['js']['config']));
        self::assertStringNotContainsString('computed result', json_encode($answer));
        $answer['steps']['js']['config'] = [
            'code' => 'export default () => ({other: true})',
            'inputs' => '{"x":"trigger.name"}', 'outputs' => '{"other":"boolean"}',
        ];
        $issues = $open = [];
        $updated = $this->_objectManager->get(\MageOS\WorkflowsAi\Model\Draft\DraftCompiler::class)
            ->compile($answer, 'Keep the calculation', $current, $issues, $open);
        self::assertSame([], $issues);
        self::assertSame(
            json_decode($fields['definition'], true)['steps']['js']['config'],
            json_decode($updated['definition'], true)['steps']['js']['config']
        );
    }

    private function denyCode(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), ScriptAccess::RESOURCE);
    }

    private function preview(): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
        ] + $this->fields());
        $this->dispatch($this->uri);
        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }

    private function fields(): array
    {
        return [
            'name' => 'Order calculation', 'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created', 'entity_type' => 'sales_order',
            'definition' => json_encode(['schema' => 5, 'entry' => 'js', 'steps' => [
                'js' => [
                    'type' => 'action', 'action' => 'flow.run_code', 'next' => null,
                    'config' => [
                        'inputs' => '{}', 'outputs' => '{"result":"string"}',
                        'code' => 'export default () => ({ result: "computed result" })',
                    ],
                ],
            ]], JSON_THROW_ON_ERROR),
        ];
    }
}
