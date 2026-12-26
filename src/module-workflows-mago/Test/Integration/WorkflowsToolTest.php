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
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsMago\Model\Catalog;
use MageOS\WorkflowsMago\Model\DraftRequest;
use MageOS\WorkflowsMago\Model\EditorConfig;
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
            $request->setControllerName('workflow');
            $request->setActionName('index');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
            $request->setActionName('history');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BOTH, $config->getDisplayMode());
            $request->setModuleName('mageos_workflows_canvas');
            self::assertSame(RepositoryInterface::DISPLAY_MODE_BUTTON, $config->getDisplayMode());
        } finally {
            $request->setModuleName($original);
            $request->setControllerName($controller);
            $request->setActionName($action);
        }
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
        $guide = new Guide($config, $acl, $editor, $provider);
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
        foreach (['workflowRequest', 'workflowResults'] as $name) {
            self::assertContains($name, $widgets->getTypes());
            self::assertStringContainsString('"' . $name . '"', $widgets->toPromptSection());
        }
        $tool = Bootstrap::getObjectManager()->get(ToolRegistry::class)->getToolByName('workflows');
        self::assertInstanceOf(Workflows::class, $tool);
        self::assertTrue($tool->isReadOnly());
        self::assertSame(Workflows::VIEW, $tool->getMagentoAcl());
        self::assertSame(Workflows::MANAGE, $tool->getActionAcl([]));
        foreach (['find', 'runs', 'templates', 'draft'] as $action) {
            $input = ['action' => $action];
            self::assertTrue($tool->isReadOnlyAction($input));
            self::assertArrayHasKey('error', $this->tool([])->execute($input));
        }
        $viewer = $this->tool([Workflows::VIEW]);
        self::assertArrayHasKey('items', $viewer->execute(['action' => 'runs']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'draft']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'templates']));
        self::assertArrayHasKey('error', $this->tool()->execute(['action' => 'enable']));
        self::assertArrayHasKey('error', $this->tool()->execute(['action' => 'draft', 'workflow_id' => 'wrong']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'status' => 'anything']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'period' => 'arbitrary']));
        self::assertArrayHasKey('error', $viewer->execute(['action' => 'runs', 'mode' => 'anything']));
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
            'catalog' => $om->create(Catalog::class, ['editor' => $editor]),
        ];
        if ($requests !== null) {
            $arguments['requests'] = $requests;
        }
        return Bootstrap::getObjectManager()->create(Workflows::class, $arguments);
    }
}
