<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Integration;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsMago\Model\Assistant;
use MageOS\WorkflowsMago\Model\Capabilities;
use MageOS\WorkflowsMago\Model\Catalog;
use MageOS\WorkflowsMago\Model\DraftRequest;
use MageOS\WorkflowsMago\Model\EditorConfig;
use MageOS\WorkflowsMago\Model\Outline;
use MageOS\WorkflowsMago\Model\Overview;
use MageOS\WorkflowsMago\Model\Workflows;
use MageOS\WorkflowsMago\ViewModel\Guide;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Service\Ai\AnswerWidgets;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
 */
class WorkflowsToolTest extends TestCase
{
    /**
     * The dock must leave the fixed canvas controls free, even after changing screens.
     *
     * @magentoConfigFixture default/mago/chat/display_mode both
     */
    public function testTheToolbarStaysAccessible(): void
    {
        $om = Bootstrap::getObjectManager();
        $config = $om->get(RepositoryInterface::class);
        $request = $om->get(RequestInterface::class);
        $original = $request->getModuleName();
        $controller = $request->getControllerName();
        $action = $request->getActionName();
        try {
            $request->setModuleName('mageos_workflows');
            $request->setControllerName('help');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
            $request->setControllerName('template');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
            $request->setControllerName('workflow');
            $request->setActionName('index');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
            $request->setActionName('history');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BOTH, $config->getDisplayMode());
            $request->setControllerName('execution');
            foreach (['index', 'view'] as $page) {
                $request->setActionName($page);
                self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
            }
            $request->setActionName('lost');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BOTH, $config->getDisplayMode());
            $request->setModuleName('mageos_workflows_canvas');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
        } finally {
            $request->setModuleName($original);
            $request->setControllerName($controller);
            $request->setActionName($action);
        }
    }

    /**
     * @magentoConfigFixture default/mago/chat/display_mode both
     */
    public function testTheAssistantLeavesSetupFieldsUncoveredOnlyOnWorkflowLinks(): void
    {
        $om = Bootstrap::getObjectManager();
        $config = $om->get(RepositoryInterface::class);
        $request = $om->get(RequestInterface::class);
        $request->setRouteName('adminhtml');
        $request->setControllerName('system_config');
        $request->setActionName('edit');
        $request->setParam('section', 'reports');
        self::assertSame(RepositoryInterface::DISPLAY_MODE_BOTH, $config->getDisplayMode());
        $request->setParam('from_workflows', '1');
        foreach (['reports', 'mageos_ai', 'mago'] as $section) {
            $request->setParam('section', $section);
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
        }
        $request->setParam('section', 'general');
        self::assertSame(RepositoryInterface::DISPLAY_MODE_BOTH, $config->getDisplayMode());
    }

    /** A custom assistant name should appear only for a merchant who can actually use this shortcut. */
    public function testGuideShortcut(): void
    {
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('getAssistantName')->willReturn('Store helper');
        $config->method('isEnabled')->willReturn(false, true, true, true, true, true, true);
        $editor = $this->createStub(EditorUrl::class);
        $editor->method('hasVisualEditor')->willReturn(false, true, true);
        $provider = $this->createMock(Provider::class);
        $provider->expects(self::exactly(2))->method('isAvailable')->willReturn(false, true);
        $denied = null;
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static function ($resource) use (&$denied): bool {
            return $resource !== $denied;
        });
        $guide = new Guide($config, $acl, $editor, $provider, $this->assistant());
        self::assertNull($guide->getAssistantName());
        foreach (['MagoAssistant_Mago::assistant_read', Workflows::VIEW, Workflows::MANAGE] as $denied) {
            self::assertNull($guide->getAssistantName());
        }
        $denied = null;
        self::assertNull($guide->getAssistantName());
        self::assertNull($guide->getAssistantName());
        self::assertSame('Store helper', $guide->getAssistantName());
    }

    /** A link is no longer sufficient after the person loses access to Mago. */
    public function testTheEditorRechecksAssistantAccess(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn ($name) => $name === 'suggestion'
            ? str_repeat('a', 32) : null);
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static fn ($resource) => $resource !== Workflows::ASSISTANT);
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('isEnabled')->willReturn(true);
        $requests = $this->createMock(DraftRequest::class);
        $requests->expects(self::never())->method('read');
        $editor = Bootstrap::getObjectManager()->create(EditorConfig::class, [
            'request' => $request,
            'config' => $config,
            'authorization' => $acl,
            'requests' => $requests,
        ]);
        self::assertSame([], $editor->getConfig());
    }

    /** A store with no workflow AI service still has a useful starting point. */
    public function testWithoutAProvider(): void
    {
        $provider = $this->createStub(Provider::class);
        $provider->method('isAvailable')->willReturn(false);
        $requests = Bootstrap::getObjectManager()->create(DraftRequest::class, ['provider' => $provider]);
        $result = $requests->prepare('Hold large orders', null, 28);
        self::assertStringContainsString('mageos_workflows/template', $result['admin_url']);
        self::assertArrayNotHasKey('expires_in_minutes', $result);
    }

    /** The chat discovers this skill through DI. Reading a record never offers a write operation. */
    public function testRegistrationAndPermissions(): void
    {
        $widgets = Bootstrap::getObjectManager()->get(AnswerWidgets::class);
        foreach (['workflowRequest', 'workflowResults', 'workflowCapabilities', 'workflowOverview', 'workflowRun'] as $name) {
            self::assertContains($name, $widgets->getTypes());
            self::assertStringContainsString('"' . $name . '"', $widgets->toPromptSection());
        }
        $tool = Bootstrap::getObjectManager()->get(ToolRegistry::class)->getToolByName('workflows');
        self::assertInstanceOf(Workflows::class, $tool);
        self::assertTrue($tool->isReadOnly());
        self::assertSame(Workflows::VIEW, $tool->getMagentoAcl());
        self::assertSame(Workflows::MANAGE, $tool->getActionAcl([]));
        foreach (['find', 'explain', 'runs', 'explain_run', 'capabilities', 'templates', 'draft', 'test_cases'] as $action) {
            $input = ['action' => $action];
            self::assertTrue($tool->isReadOnlyAction($input));
            self::assertArrayHasKey('error', $this->tool([])->execute($input));
        }
        $viewer = $this->tool([Workflows::VIEW]);
        self::assertArrayHasKey('items', $viewer->execute(['action' => 'runs']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'draft']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'templates']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'capabilities']));
        self::assertArrayHasKey('error', $this->tool()->execute(['action' => 'enable']));
        self::assertArrayHasKey('error', $this->tool()->execute(['action' => 'draft', 'workflow_id' => 'wrong']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'status' => 'anything']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'period' => 'arbitrary']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'mode' => 'anything']));
        self::assertNull($viewer->getActionAcl(['action' => 'explain']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'explain']));
        foreach ([false, 0, 1.0, 'abc', 2147483647] as $id) {
            self::assertArrayHasKey('error', $viewer->execute(['action' => 'explain', 'workflow_id' => $id]));
        }
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'find', 'state' => 'anything']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'state' => 'off']));
    }

    public function testTheAssistantCanOnlyOpenTheTestPanelAfterAnExplicitChoice(): void
    {
        $allowed = [Workflows::VIEW, Workflows::MANAGE, 'MageOS_Workflows::dry_run'];
        $tool = $this->tool($allowed);
        $workflow = $tool->execute(['action' => 'find'])['items'][0];
        $id = $workflow['workflow_id'];
        $input = ['action' => 'test_cases', 'workflow_id' => $id];
        self::assertContains('test_cases', $tool->getParameterSchema()['properties']['action']['enum']);
        self::assertSame(Workflows::MANAGE, $tool->getActionAcl($input));
        self::assertArrayHasKey('error', $this->tool()->execute($input));
        self::assertArrayHasKey('error', $this->tool([Workflows::VIEW, 'MageOS_Workflows::dry_run'])->execute($input));
        self::assertArrayHasKey('error', $tool->execute(['action' => 'test_cases']));
        self::assertArrayHasKey('error', $tool->execute($input + ['query' => 'anything']));
        self::assertArrayHasKey('error', $tool->execute(['action' => 'test_cases', 'workflow_id' => 2147483647]));
        $answer = $tool->execute($input);
        self::assertSame(['items', 'more'], array_keys($answer));
        self::assertCount(1, $answer['items']);
        self::assertSame(['name', 'admin_url'], array_keys($answer['items'][0]));
        self::assertSame($workflow['name'], $answer['items'][0]['name']);
        self::assertSame($workflow['admin_url'] . '#test', $answer['items'][0]['admin_url']);
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 0
     */
    public function testProductVisitSetupOnlyOffersALinkToStaffWhoCanChangeReporting(): void
    {
        $base = [Workflows::VIEW, Workflows::MANAGE];
        $input = ['action' => 'capabilities', 'query' => 'product visits', 'kind' => 'action'];
        self::assertSame([], $this->tool($base)->execute($input)['items']);
        $base[] = 'Magento_Reports::viewed';
        $item = $this->tool($base)->execute($input)['items'][0];
        self::assertSame('Group Product Visits', $item['capability']);
        self::assertSame('ask_admin', $item['setup']);
        self::assertArrayNotHasKey('admin_url', $item);
        self::assertArrayNotHasKey('next_step', $item);
        $base[] = 'Magento_Reports::reports';
        $tool = $this->tool($base);
        $response = $tool->execute($input);
        $item = $response['items'][0];
        self::assertSame('needs_setup', $item['setup']);
        self::assertStringContainsString('system_config/edit/section/reports/from_workflows/1', $item['admin_url']);
        self::assertStringContainsString('Enable Reports', $item['next_step']);
        self::assertStringContainsString('Enable "Product View" Report', $item['next_step']);
        self::assertSame(['kind', 'capability', 'description', 'setup', 'admin_url', 'next_step'], array_keys($item));
        $privacy = Bootstrap::getObjectManager()->get(PrivacyFilter::class);
        $fields = $tool->getFieldClassification('capabilities');
        self::assertSame([], $privacy->findUndeclaredPaths($fields, $response));
        $sent = $privacy->filter($fields, $response);
        self::assertSame($item['next_step'], $sent['items'][0]['next_step']);
        self::assertNotSame($item['admin_url'], $sent['items'][0]['admin_url']);
    }

    public function testRunCodeIsDiscoverableByPermissionWithoutSendingCodeOrDeploymentPaths(): void
    {
        $base = [Workflows::VIEW, Workflows::MANAGE, 'MageOS_Workflows::action_flow'];
        $input = ['action' => 'capabilities', 'query' => 'Run Code', 'kind' => 'action'];
        self::assertNotContains('Run Code', array_column($this->tool($base)->execute($input)['items'], 'capability'));
        if (!Bootstrap::getObjectManager()->get(\MageOS\Workflows\Model\Action\ActionPool::class)->has('flow.run_code')) {
            return;
        }
        $base[] = 'MageOS_WorkflowsCode::run_code';
        $items = array_column($this->tool($base)->execute($input)['items'], null, 'capability');
        self::assertArrayHasKey('Run Code', $items);
        self::assertSame(['kind', 'capability', 'description', 'setup'], array_keys($items['Run Code']));
        self::assertContains($items['Run Code']['setup'], ['needs_setup', 'saved_untested']);
        self::assertStringNotContainsString('/bin/', json_encode($items));
    }

    public function testCapabilitiesUseTheInstalledTriggersAndMaskSetupLinks(): void
    {
        $tool = $this->tool();
        $input = ['action' => 'capabilities', 'query' => 'inventory', 'kind' => 'trigger'];
        self::assertSame(Workflows::MANAGE, $tool->getActionAcl($input));
        self::assertContains('capabilities', $tool->getParameterSchema()['properties']['action']['enum']);
        $result = $tool->execute($input);
        $om = Bootstrap::getObjectManager();
        $labels = array_column($result['items'], 'capability');
        foreach ($om->get(TriggerMetadataProviderInterface::class)->getTriggers() as $trigger) {
            if ($trigger->isAvailable() && str_starts_with($trigger->getEvent(), 'inventory.')) {
                self::assertContains($trigger->getLabel(), $labels);
            }
        }
        self::assertSame(0, $result['action_count']);
        self::assertSame([], $tool->execute(['action' => 'capabilities', 'query' => 'unknownchannel999'])['items']);
        $result['items'][] = [
            'kind' => 'action',
            'capability' => 'Send a message',
            'setup' => 'needs_setup',
            'admin_url' => 'https://store.example/admin/mageos_workflows/connection/index/',
        ];
        $privacy = $om->get(PrivacyFilter::class);
        $fields = $tool->getFieldClassification('capabilities');
        self::assertSame([], $privacy->findUndeclaredPaths($fields, $result));
        $sent = $privacy->filter($fields, $result);
        self::assertSame($result['trigger_count'], $sent['trigger_count']);
        self::assertSame('Send a message', $sent['items'][count($labels)]['capability']);
        self::assertStringNotContainsString('store.example', json_encode($sent, JSON_THROW_ON_ERROR));
    }

    public function testCapabilityQuestionsDoNotTakeWorkflowOrRunParameters(): void
    {
        $tool = $this->tool();
        foreach ([['kind' => 'step'], ['query' => []], ['workflow_id' => 1], ['run_id' => 2], ['state' => 'on']] as $params) {
            self::assertArrayHasKey('error', $tool->execute(['action' => 'capabilities'] + $params));
        }
        self::assertArrayHasKey('error', $tool->execute(['action' => 'templates', 'kind' => 'action']));
    }

    public function testANewDraftIsNeverDescribedAsPublished(): void
    {
        $om = Bootstrap::getObjectManager();
        $id = $om->get(WorkflowLifecycle::class)->saveDraft(null, [
            'name' => 'Hold for review',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'definition' => json_encode([
                'schema' => 1,
                'entry' => 'hold',
                'steps' => [
                    'hold' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => null],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        $tool = $this->tool();
        $result = $tool->execute(['action' => 'explain', 'workflow_id' => $id]);
        self::assertSame('off', $result['state']);
        self::assertSame(0, $result['version']);
        self::assertArrayNotHasKey('published_summary', $result);
        self::assertSame("Order Created\nHold Order", $result['draft_summary']);
        $filter = $om->get(PrivacyFilter::class);
        $masked = $filter->filter($tool->getFieldClassification('explain'), $result);
        self::assertStringStartsWith('mago://draft_', $masked['draft_summary']);
    }

    public function testThePublishedWorkflowAndItsDraftStayDistinctAndLocal(): void
    {
        $om = Bootstrap::getObjectManager();
        $tool = $this->tool([Workflows::VIEW]);
        $query = ['action' => 'find', 'query' => 'Execution seed'];
        $item = $tool->execute($query + ['state' => 'on'])['items'][0];
        $id = $item['workflow_id'];
        self::assertFalse($item['has_draft']);
        self::assertSame([], $tool->execute($query + ['state' => 'off'])['items']);
        self::assertSame([], $tool->execute($query + ['state' => 'draft'])['items']);
        self::assertCount(1, $tool->execute(['action' => 'runs', 'query' => 'Execution seed'])['items']);
        self::assertSame([], $tool->execute(['action' => 'runs', 'query' => '%'])['items']);
        $explain = ['action' => 'explain', 'workflow_id' => $id];
        $before = $tool->execute($explain);
        self::assertArrayNotHasKey('draft_summary', $before);
        self::assertStringContainsString('Order Created', $before['published_summary']);
        self::assertStringContainsString('Add Order Comment', $before['published_summary']);
        self::assertStringNotContainsString('seeded execution', json_encode($before, JSON_THROW_ON_ERROR));
        if (isset($before['admin_url'])) {
            self::assertStringContainsString('/canvas/view/', $before['admin_url']);
        }
        $definition = [
            'schema' => 1,
            'entry' => 'a',
            'steps' => [
                'a' => [
                    'type' => 'action',
                    'action' => 'order.hold',
                    'config' => ['note' => 'Do not share this note'],
                    'next' => null,
                ],
            ],
        ];
        $drafts = $om->get(WorkflowDraft::class);
        $drafts->save($id, [
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'definition' => json_encode($definition, JSON_THROW_ON_ERROR),
        ], $item['version'], '2026-04-04 10:00:00', 'Author of this draft');
        $original = $drafts->get($id);
        $draft = $tool->execute($query + ['state' => 'draft'])['items'][0];
        self::assertTrue($draft['has_draft']);
        self::assertSame('on', $draft['state']);
        self::assertArrayNotHasKey('draft_summary', $draft);
        $after = $tool->execute($explain);
        self::assertSame($before['published_summary'], $after['published_summary']);
        self::assertStringContainsString('Hold Order', $after['draft_summary']);
        self::assertStringNotContainsString('Author of this draft', json_encode($after, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Do not share', json_encode($after, JSON_THROW_ON_ERROR));
        self::assertSame($original, $drafts->get($id));

        $filter = $om->get(PrivacyFilter::class);
        $classification = $tool->getFieldClassification('explain');
        self::assertSame([], $filter->findUndeclaredPaths($classification, $after));
        $model = $filter->filter($classification, $after);
        self::assertStringStartsWith('mago://published_', $model['published_summary']);
        self::assertStringStartsWith('mago://draft_', $model['draft_summary']);
        foreach (['published_summary', 'draft_summary', 'name'] as $key) {
            self::assertNotSame($after[$key], $model[$key]);
        }
        self::assertStringNotContainsString('Hold Order', json_encode($model, JSON_THROW_ON_ERROR));
    }

    public function testOnlyAWellUnderstoodGuardIsPresentedAsACondition(): void
    {
        $outline = Bootstrap::getObjectManager()->get(Outline::class);
        $graph = [
            'schema' => 1,
            'entry' => 'a',
            'steps' => [
                'a' => [
                    'type' => 'branch',
                    'conditions_serialized' => json_encode([
                        'type' => 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\Combine',
                        'aggregator' => 'all',
                        'value' => '1',
                        'conditions' => [[
                            'type' => 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\Attribute',
                            'attribute' => 'grand_total',
                            'operator' => '>',
                            'value' => '750',
                        ]],
                    ], JSON_THROW_ON_ERROR),
                    'on_true' => 'b',
                    'on_false' => null,
                ],
                'b' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => null],
            ],
        ];
        $summary = static fn (array $graph): string => $outline->describe(
            'event',
            'sales.order.created',
            null,
            json_encode($graph, JSON_THROW_ON_ERROR),
            false,
            false
        );
        self::assertSame("Order Created\nIf the order total is over 750\nHold Order", $summary($graph));
        $graph['steps']['a']['on_false'] = 'c';
        $graph['steps']['c'] = ['type' => 'action', 'action' => 'private.code', 'config' => [], 'next' => null];
        self::assertStringContainsString('Depending on the path', $summary($graph));
        self::assertStringNotContainsString('private.code', $summary($graph));
        self::assertStringNotContainsString('750', $summary($graph));
        // Two paths that meet twice, with as many steps as the outline can show
        $split = ['type' => 'branch', 'conditions_serialized' => null];
        $hold = ['type' => 'action', 'action' => 'order.hold', 'config' => []];
        self::assertStringNotContainsString('More steps', $summary(['schema' => 1, 'entry' => 'a', 'steps' => [
            'a' => $split + ['on_true' => 'b', 'on_false' => 'c'],
            'b' => $split + ['on_true' => 'd', 'on_false' => 'e'],
            'c' => $split + ['on_true' => 'd', 'on_false' => 'e'],
            'd' => $hold + ['next' => 'f'],
            'e' => $hold + ['next' => 'f'],
            'f' => $hold + ['next' => null],
        ]]));
        $custom = $outline->describe('event', 'private.event', null, '{invalid', false, false);
        self::assertStringNotContainsString('private.event', $custom);
    }

    /** Exercise Mago's own privacy filter and the real list queries. */
    public function testListAndRunsDoNotExposeDefinitionsOrPeople(): void
    {
        $tool = $this->tool();
        $result = $tool->execute(['action' => 'find', 'query' => 'Execution seed']);
        self::assertCount(1, $result['items']);
        $item = $result['items'][0];
        self::assertSame('Execution seed workflow', $item['name']);
        self::assertSame('on', $item['state']);
        self::assertSame('event', $item['start']);
        self::assertArrayNotHasKey('definition', $item);
        self::assertArrayNotHasKey('trigger_ref', $item);
        self::assertSame([], $tool->execute(['action' => 'find', 'query' => '%'])['items']);

        $filter = Bootstrap::getObjectManager()->get(PrivacyFilter::class);
        $masked = $filter->filter($tool->getFieldClassification('find'), $result);
        self::assertNotSame($item['name'], $masked['items'][0]['name']);
        self::assertSame($item['workflow_id'], $masked['items'][0]['workflow_id']);
        if (isset($item['admin_url'])) {
            self::assertNotSame($item['admin_url'], $masked['items'][0]['admin_url']);
        }

        $params = ['action' => 'runs', 'workflow_id' => $item['workflow_id']];
        self::assertSame([], $tool->execute($params + ['status' => 'failed'])['items']);
        $runs = $tool->execute($params + ['status' => 'complete']);
        self::assertCount(1, $runs['items']);
        $run = $runs['items'][0];
        self::assertSame('live', $run['mode']);
        self::assertStringContainsString('execution/view', $run['admin_url']);
        self::assertSame(
            ['run_id', 'workflow_id', 'name', 'status', 'mode', 'started_local', 'admin_url'],
            array_keys($run)
        );
        self::assertSame($item['name'], $run['name']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \S+$/', $run['started_local']);
        $masked = $filter->filter($tool->getFieldClassification('runs'), $runs);
        self::assertNotSame($run['name'], $masked['items'][0]['name']);
        self::assertNotSame($run['admin_url'], $masked['items'][0]['admin_url']);
        self::assertSame([], $filter->findUndeclaredPaths($tool->getFieldClassification('runs'), $runs));

        $today = $tool->execute($params + ['period' => 'today']);
        self::assertNotEmpty($today['period']);
        self::assertCount(1, $today['items']);
        self::assertSame([], $tool->execute($params + ['period' => 'last_week'])['items']);
        self::assertSame([], $filter->findUndeclaredPaths($tool->getFieldClassification('runs'), $today));
    }

    /**
     * A test must not be reported as a live incident.
     *
     * @magentoConfigFixture default/general/locale/timezone Europe/Berlin
     */
    public function testRunsSeparateLiveAndTestActivity(): void
    {
        $tool = $this->tool();
        $id = $tool->execute(['action' => 'find', 'query' => 'Execution seed'])['items'][0]['workflow_id'];
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('mageos_workflow_execution'),
            ['mode' => 'dry_run', 'status' => 'failed', 'triggered_at' => '2025-01-21 20:15:00'],
            ['workflow_id = ?' => $id]
        );
        $input = ['action' => 'runs', 'workflow_id' => $id, 'status' => 'failed'];
        self::assertSame([], $tool->execute($input)['items']);
        $tests = $tool->execute($input + ['mode' => 'dry_run']);
        self::assertCount(1, $tests['items']);
        self::assertSame('dry_run', $tests['items'][0]['mode']);
        self::assertSame('2025-01-21 21:15:00 CET', $tests['items'][0]['started_local']);
        self::assertSame($tests['items'], $tool->execute($input + ['mode' => 'all'])['items']);
    }

    /** A run number cannot stand in for a workflow. Only the exact run can supply the next steps. */
    public function testRunGuidanceRequiresViewAndAnUnambiguousRunNumber(): void
    {
        $viewer = $this->tool([Workflows::VIEW]);
        $id = $viewer->execute(['action' => 'runs'])['items'][0]['run_id'];
        $input = ['action' => 'explain_run', 'run_id' => $id];
        self::assertNull($viewer->getActionAcl($input));
        self::assertArrayHasKey('error', $this->tool([])->execute($input));
        self::assertArrayHasKey('error', $viewer->execute($input + ['workflow_id' => $id]));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'run_id' => $id]));
        foreach ([null, 0, -1, true, '1.0', '7abc', []] as $wrong) {
            self::assertArrayHasKey('error', $viewer->execute(['action' => 'explain_run', 'run_id' => $wrong]));
        }
        $missing = $viewer->execute(['action' => 'explain_run', 'run_id' => 999999999]);
        self::assertStringContainsString('unavailable', $missing['progress']);
        self::assertStringContainsString('execution/index', $missing['admin_url']);
        self::assertArrayNotHasKey('status', $missing);
        $run = $viewer->execute($input);
        self::assertSame($id, $run['run_id']);
        self::assertSame('complete', $run['status']);
        self::assertStringContainsString('One step completed', $run['progress']);
        self::assertStringContainsString('/execution_id/' . $id . '/', $run['admin_url']);
        $privacy = Bootstrap::getObjectManager()->get(PrivacyFilter::class);
        $fields = $viewer->getFieldClassification('explain_run');
        self::assertSame([], $privacy->findUndeclaredPaths($fields, $run));
        $masked = $privacy->filter($fields, $run);
        foreach (['progress', 'guidance', 'admin_url'] as $key) {
            self::assertNotSame($run[$key], $masked[$key]);
        }
    }

    /**
     * The same loaded tool sees the latest status, independently of the current definition.
     *
     * @magentoConfigFixture default/general/locale/timezone Europe/Berlin
     */
    public function testRunGuidanceSeparatesWaitsFailuresAndTestsWithoutSharingData(): void
    {
        $tool = $this->tool([Workflows::VIEW]);
        $id = $tool->execute(['action' => 'runs'])['items'][0]['run_id'];
        $input = ['action' => 'explain_run', 'run_id' => (string) $id];
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $runs = $resource->getTableName('mageos_workflow_execution');
        $steps = $resource->getTableName('mageos_workflow_execution_step');
        $where = ['execution_id = ?' => $id];
        $db->update($steps, [
            'step_key' => 'confidential',
            'input' => '{"confidential":true}',
            'result' => '{"confidential":true}',
            'error' => 'confidential',
            'status' => 'waiting',
            'resume_at' => '2025-01-21 20:15:00',
        ], $where);
        $db->update($runs, ['context' => '{"confidential":true}', 'status' => 'waiting'], $where);
        foreach (['approval' => 'approver', 'event' => 'event', 'retry' => 'automatic retry', 'time' => 'timing'] as $wait => $hint) {
            $db->update($runs, ['waiting_for' => $wait], $where);
            $run = $tool->execute($input);
            self::assertStringNotContainsString('confidential', (string) json_encode($run));
            self::assertStringContainsString($hint, $run['guidance']);
            self::assertSame(in_array($wait, ['retry', 'time'], true), str_contains($run['progress'], '21:15:00 CET'));
        }
        $db->update($steps, ['status' => 'failed'], $where);
        $db->update($runs, ['status' => 'failed'], $where);
        $failed = $tool->execute($input);
        self::assertStringContainsString('already finished', $failed['guidance']);
        self::assertStringNotContainsString('confidential', (string) json_encode($failed));
        // Only an item of a loop can fail without stopping the run
        $db->update($steps, ['iteration' => 0], $where);
        $db->update($runs, ['status' => 'complete'], $where);
        $partly = $tool->execute($input);
        self::assertStringContainsString('with errors', $partly['progress']);
        self::assertStringContainsString('with errors', $partly['guidance']);
        $db->update($steps, [
            'iteration' => null,
            'status' => 'complete',
            'result' => '{"status":"skipped","output":{"reason":"confidential"}}',
        ], $where);
        $idle = $tool->execute($input);
        self::assertStringContainsString('Nothing to do', $idle['progress']);
        self::assertStringContainsString('nothing to do', $idle['guidance']);
        self::assertStringNotContainsString('confidential', (string) json_encode($idle));
        $db->update($runs, ['status' => 'failed', 'mode' => 'dry_run'], $where);
        $test = $tool->execute($input);
        self::assertStringContainsString('Test run', $test['progress']);
        self::assertStringContainsString('This was a test', $test['guidance']);
        self::assertStringNotContainsString('retry', $test['guidance']);
    }

    /** Seeing the shortcut for a run does not grant drafting access. */
    public function testExplainShortcutNeedsTheAssistantAndWorkflowAccessOnly(): void
    {
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('getAssistantName')->willReturn('Store helper');
        $config->method('isEnabled')->willReturn(true, true, true, false);
        $acl = $this->createStub(AuthorizationInterface::class);
        $allowed = [Workflows::VIEW];
        $acl->method('isAllowed')->willReturnCallback(static function ($resource) use (&$allowed): bool {
            return in_array($resource, $allowed, true);
        });
        $guide = new Guide(
            $config,
            $acl,
            $this->createStub(EditorUrl::class),
            $this->createStub(Provider::class),
            $this->assistant()
        );
        self::assertNull($guide->getRunAssistantName());
        $allowed = [Workflows::ASSISTANT];
        self::assertNull($guide->getRunAssistantName());
        $allowed[] = Workflows::VIEW;
        self::assertSame('Store helper', $guide->getRunAssistantName());
        self::assertNull($guide->getRunAssistantName());
    }

    /** A permitted skill with a configured chat service, independent of the workflow drafting service. */
    private function assistant(): Assistant
    {
        $assistant = $this->createStub(Assistant::class);
        $assistant->method('hasSkill')->willReturn(true);
        $assistant->method('isConfigured')->willReturn(true);
        return $assistant;
    }

    /** The compatible template opens for setup without installing anything. */
    public function testTemplateSearch(): void
    {
        $result = $this->tool()->execute(['action' => 'templates', 'query' => 'fraud']);
        self::assertLessThanOrEqual(8, count($result['items']));
        self::assertNotEmpty($result['items']);
        self::assertStringContainsString('fraud', strtolower($result['items'][0]['template']));
        self::assertStringContainsString('high-value-order-fraud-hold', $result['items'][0]['admin_url']);
        self::assertArrayNotHasKey('questions', $result['items'][0]);
    }

    /** Opening or revisiting a suggestion is only a preview, limited to its intended person and workflow. */
    public function testDraftLinkIsPrivateAndCreatesNothing(): void
    {
        $om = Bootstrap::getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $counts = static fn (): array => array_map(
            static fn (string $table): int => (int) $db->fetchOne(
                $db->select()->from($resource->getTableName($table), 'COUNT(*)')
            ),
            ['mageos_workflow', 'mageos_workflow_draft', 'mageos_workflow_execution']
        );
        $before = $counts();
        $provider = $this->createStub(Provider::class);
        $provider->method('isAvailable')->willReturn(true);
        $requests = $om->create(DraftRequest::class, ['provider' => $provider]);
        $tool = $this->tool(requests: $requests);
        $prompt = 'Hold orders over 500 and add a comment';
        $input = ['action' => 'draft', 'request' => $prompt, '_admin_user_id' => 28];
        $id = $tool->execute(['action' => 'find', 'query' => 'Execution seed'])['items'][0]['workflow_id'];
        foreach ([null, $id] as $workflowId) {
            $link = $tool->execute($input + ['workflow_id' => $workflowId]);
            self::assertSame($workflowId === null, $link['new_workflow']);
            self::assertStringNotContainsString('Hold', $link['admin_url']);
            self::assertSame(1, preg_match('~/suggestion/([a-f0-9]{32})/~', $link['admin_url'], $match));
            self::assertSame('', $requests->read($match[1], 29, $workflowId));
            self::assertSame('', $requests->read($match[1], 28, $workflowId === null ? $id : null));
            self::assertSame($prompt, $requests->read($match[1], 28, $workflowId));
            self::assertSame($prompt, $requests->read($match[1], 28, $workflowId));
        }
        self::assertSame('', $requests->read('wrong', 28, null));
        self::assertArrayHasKey('error', $requests->prepare('', null, 28));
        self::assertArrayHasKey('error', $requests->prepare(str_repeat('a', 2001), null, 28));
        self::assertArrayHasKey('error', $requests->prepare($prompt, null, 0));
        self::assertArrayHasKey('error', $requests->prepare($prompt, 99999999, 28));
        self::assertSame($before, $counts());
    }

    /**
     * Execute as a role with just the listed permissions.
     *
     * @param string[] $allowed
     * @param DraftRequest|null $requests
     * @return Workflows
     */
    private function tool(
        array $allowed = [Workflows::VIEW, Workflows::MANAGE],
        ?DraftRequest $requests = null
    ): Workflows {
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static fn ($resource) => in_array($resource, $allowed, true));
        $om = Bootstrap::getObjectManager();
        $editor = $om->create(EditorUrl::class, ['authorization' => $acl]);
        $arguments = [
            'authorization' => $acl,
            'capabilities' => $om->create(Capabilities::class, ['authorization' => $acl]),
            'catalog' => $om->create(Catalog::class, ['editor' => $editor]),
            'overview' => $om->create(Overview::class, ['editor' => $editor]),
        ];
        if ($requests !== null) {
            $arguments['requests'] = $requests;
        }
        return Bootstrap::getObjectManager()->create(Workflows::class, $arguments);
    }
}
