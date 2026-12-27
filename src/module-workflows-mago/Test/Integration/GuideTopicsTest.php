<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Integration;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Help;
use MageOS\WorkflowsAdminUi\Model\AiSetup;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsMago\Model\Assistant;
use MageOS\WorkflowsMago\Model\DraftRequest;
use MageOS\WorkflowsMago\Model\EditorConfig;
use MageOS\WorkflowsMago\Model\Workflows;
use MageOS\WorkflowsMago\Plugin\GuideTopics;
use MageOS\WorkflowsMago\ViewModel\Guide;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Service\Ai\Client;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class GuideTopicsTest extends TestCase
{
    /** The current account's skill takes precedence even with full access to the admin. */
    public function testTheAssistantRespectsIndividualSkillSettings(): void
    {
        $om = Bootstrap::getObjectManager();
        $resource = $om->get(ResourceConnection::class);
        $resource->getConnection()->insertMultiple($resource->getTableName('mago_skill_permission'), [
            ['admin_user_id' => 417, 'skill_name' => 'workflows', 'permission' => 'disabled'],
            ['admin_user_id' => 418, 'skill_name' => 'workflows', 'permission' => 'read'],
        ]);
        $session = $om->get(Session::class);
        $oldUser = $session->getUser();
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturn(true);
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('resolve');
        $assistant = new Assistant($session, new PermissionChecker($resource, $acl), $client);

        try {
            $session->setUser(new DataObject(['id' => 417]));
            self::assertFalse($assistant->hasSkill());
            $config = $this->createStub(RepositoryInterface::class);
            $config->method('isEnabled')->willReturn(true);
            $guide = new Guide(
                $config,
                $acl,
                $this->createStub(EditorUrl::class),
                $this->createStub(Provider::class),
                $assistant
            );
            self::assertNull($guide->getAssistantName());
            self::assertNull($guide->getRunAssistantName());
            self::assertNull($guide->getSetupAssistantName());
            $plugin = new GuideTopics($guide, $acl, $config, $this->createStub(AiSetup::class));
            self::assertSame([], $plugin->afterGetTopics($this->createStub(Help::class), []));
            $request = $this->createStub(RequestInterface::class);
            $request->method('getParam')->willReturnCallback(static fn ($name) => $name === 'suggestion'
                ? str_repeat('d', 32) : null);
            $requests = $this->createMock(DraftRequest::class);
            $requests->expects(self::never())->method('read');
            $editor = new EditorConfig($request, $acl, $session, $config, $requests, $assistant);
            self::assertSame([], $editor->getConfig());
            $session->setUser(new DataObject(['id' => 418]));
            self::assertTrue($assistant->hasSkill());
            $session->unsUser();
            self::assertFalse($assistant->hasSkill());
        } finally {
            $session->setUser($oldUser);
        }
    }

    /** Resolving a missing service once does not make an AI request or show provider errors. */
    public function testTheGuideCanOpenWithoutAWorkingChatService(): void
    {
        $om = Bootstrap::getObjectManager();
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('resolve')->willThrowException(new \RuntimeException('missing'));
        $assistant = new Assistant($om->get(Session::class), $om->get(PermissionChecker::class), $client);
        self::assertFalse($assistant->isConfigured());
        self::assertFalse($assistant->isConfigured());
    }

    /** A provider administrator only has a setup question while a service is missing. */
    public function testTheWelcomeLinkHasAnAccessibleDestination(): void
    {
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static fn ($resource) => $resource !== 'MagoAssistant_Mago::config');
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('getAssistantName')->willReturn('Team helper');
        $config->method('isEnabled')->willReturn(true);
        $assistant = $this->createStub(Assistant::class);
        $assistant->method('hasSkill')->willReturn(true);
        $assistant->method('isConfigured')->willReturn(false, false, true);
        $provider = $this->createMock(Provider::class);
        $provider->expects(self::exactly(2))->method('isAvailable')->willReturn(false, true);
        $guide = new Guide($config, $acl, $this->createStub(EditorUrl::class), $provider, $assistant);

        self::assertSame('Team helper', $guide->getSetupAssistantName());
        self::assertNull($guide->getSetupAssistantName());
        self::assertNull($guide->getSetupAssistantName());
    }

    /** Read-only team members get questions they can ask, and no drafting or configuration links. */
    public function testExamplesMatchTheCurrentRole(): void
    {
        $guide = $this->createStub(Guide::class);
        $guide->method('hasAccess')->willReturn(true);
        $guide->method('getRunAssistantName')->willReturn('Team helper');
        $guide->method('getAssistantName')->willReturn(null, 'Team helper');
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturn(false, true);
        $plugin = new GuideTopics(
            $guide,
            $acl,
            $this->createStub(RepositoryInterface::class),
            $this->createStub(AiSetup::class)
        );
        $help = $this->createStub(Help::class);
        $topics = $plugin->afterGetTopics($help, [['id' => 'start']]);
        self::assertSame(['start', 'assistant'], array_column($topics, 'id'));
        self::assertSame('Ask Team helper', (string) $topics[1]['title']);
        $items = $topics[1]['items'];
        self::assertCount(2, array_column($items, 'prompt'));
        self::assertSame([], array_column($items, 'link'));
        $items = $plugin->afterGetTopics($help, [])[0]['items'];
        self::assertCount(5, array_column($items, 'prompt'));
        self::assertStringContainsString('inventory triggers', (string) $items[4]['prompt']);
        $request = (string) $items[0]['prompt'];
        self::assertStringContainsString('email me orders still awaiting a first shipment', $request);
        self::assertStringContainsString('Skip empty lists.', $request);
    }

    /** Each setup link follows the corresponding configuration permission. */
    public function testTheGuideOffersOnlyAccessibleSettings(): void
    {
        $guide = $this->createStub(Guide::class);
        $guide->method('hasAccess')->willReturn(true);
        $guide->method('getRunAssistantName')->willReturn(null);
        $config = $this->createStub(RepositoryInterface::class);
        $config->method('getAssistantName')->willReturn('Team helper');
        $acl = $this->createStub(AuthorizationInterface::class);
        $allowed = [Workflows::MANAGE];
        $acl->method('isAllowed')->willReturnCallback(static function ($resource) use (&$allowed): bool {
            return in_array($resource, $allowed, true);
        });
        $setup = $this->createStub(AiSetup::class);
        $aiUrl = '';
        $setup->method('getUrl')->willReturnCallback(static function () use (&$aiUrl): string {
            return $aiUrl;
        });
        $help = $this->createStub(Help::class);
        $help->method('getUrl')->willReturn('assistant/settings');
        $plugin = new GuideTopics($guide, $acl, $config, $setup);
        self::assertSame([], $plugin->afterGetTopics($help, []));
        $aiUrl = 'ai/setup';
        $topic = $plugin->afterGetTopics($help, [])[0];
        self::assertSame('Set up Team helper', (string) $topic['title']);
        self::assertCount(1, $topic['items']);
        self::assertSame($aiUrl, $topic['items'][0]['link']['url']);
        $allowed[] = 'MagoAssistant_Mago::config';
        $items = $plugin->afterGetTopics($help, [])[0]['items'];
        self::assertSame('assistant/settings', $items[1]['link']['url']);
        self::assertSame([], array_column($items, 'prompt'));
    }
}
