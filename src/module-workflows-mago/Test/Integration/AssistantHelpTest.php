<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Integration;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsMago\Model\Assistant;
use MageOS\WorkflowsMago\Model\Workflows;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 */
class AssistantHelpTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /** @var string */
    protected $uri = 'backend/mageos_workflows/help/index';

    /** @var string */
    protected $resource = 'MageOS_Workflows::workflows';

    /**
     * @magentoDbIsolation enabled
     * @magentoConfigFixture default/mago/general/enabled 0
     */
    public function testTheWelcomePageLeadsToTheSetupTopic(): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $this->dispatch('backend/mageos_workflows/workflow/index');
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('Start from a template', $body);
        self::assertStringContainsString('mageos_workflows/help/index', $body);
        self::assertStringContainsString('#wf-topic-assistant', $body);
        self::assertStringNotContainsString('class="wf-guide-mago"', $body);
    }

    /**
     * @magentoDbIsolation enabled
     * @magentoConfigFixture default/mago/general/enabled 0
     */
    public function testAnAuthorWhoCannotChangeSettingsStillHasBothWaysToStart(): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_AiBase::configuration');
        $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MagoAssistant_Mago::config');
        $this->dispatch('backend/mageos_workflows/workflow/index');
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('Start from a template', $body);
        self::assertStringContainsString('Start empty', $body);
        self::assertStringNotContainsString('#wf-topic-assistant', $body);
    }

    /**
     * @magentoConfigFixture default/mago/general/enabled 0
     */
    public function testTheFirstVisitLinksToBothSettings(): void
    {
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('id="wf-topic-assistant"', $body);
        self::assertStringContainsString('Open AI configuration', $body);
        self::assertStringContainsString('Open assistant settings', $body);
        self::assertStringNotContainsString('class="wf-guide__prompt"', $body);
    }

    /**
     * @magentoConfigFixture default/mago/general/enabled 0
     */
    public function testARestrictedAdministratorSeesNoConfigurationLinks(): void
    {
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_AiBase::configuration');
        $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MagoAssistant_Mago::config');
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('data-guide-play', $body);
        self::assertStringNotContainsString('id="wf-topic-assistant"', $body);
        self::assertStringNotContainsString('Open assistant settings', $body);
        self::assertStringNotContainsString('Open AI configuration', $body);
    }

    /**
     * @magentoConfigFixture default/mago/general/enabled 1
     */
    public function testAReaderCanAskAboutRunsWithoutOpeningTheEditor(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()->deny(Bootstrap::ADMIN_ROLE_ID, Workflows::MANAGE);
        $assistant = $this->createStub(Assistant::class);
        $assistant->method('hasSkill')->willReturn(true);
        $assistant->method('isConfigured')->willReturn(true);
        $this->_objectManager->addSharedInstance($assistant, Assistant::class);
        try {
            $this->dispatch($this->uri);
            $body = $this->getResponse()->getBody();
            self::assertSame(2, substr_count($body, 'class="wf-guide__prompt"'));
            self::assertStringContainsString('Show me my active workflows.', $body);
            self::assertStringContainsString('failed workflow runs', $body);
            self::assertStringNotContainsString('email me orders still awaiting a first shipment', $body);
            self::assertStringNotContainsString('class="wf-guide-mago"', $body);
        } finally {
            $this->_objectManager->removeSharedInstance(Assistant::class);
        }
    }
}
