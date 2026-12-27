<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 */
class WorkflowSettingsTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/admin/system_config/edit/section/mageos_workflows';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var int System Configuration redirects when the section is hidden from the role. */
    protected $expectedNoAccessResponseCode = 302;

    public function testTheWorkflowConfigurationFitsOnAPhone(): void
    {
        $this->dispatch($this->uri);
        $this->assertCompactForm('mageos_workflows_general');
    }

    public function testManagersWhoCanConfigureAIGetADirectLinkFromTheProviderField(): void
    {
        $this->requireModule('MageOS_WorkflowsAi');
        $this->requireModule('MageOS_AiBase');
        $this->dispatch($this->uri);
        $html = (string) $this->getResponse()->getBody();
        self::assertTrue(str_contains($html, '/section/mageos_ai/from_workflows/1/'));
    }

    public function testManagersWithoutAISettingsAccessGetAdviceInsteadOfALink(): void
    {
        $this->requireModule('MageOS_WorkflowsAi');
        $this->requireModule('MageOS_AiBase');
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'MageOS_AiBase::configuration');
        $this->dispatch($this->uri);
        $html = (string) $this->getResponse()->getBody();
        self::assertTrue(str_contains($html, 'Ask your administrator to manage AI providers.'));
        self::assertFalse(str_contains($html, '/section/mageos_ai/from_workflows/1/'));
    }

    public function testTheAISetupLinkOpensTheOriginalProviderForm(): void
    {
        $this->requireModule('MageOS_AiBase');
        $this->dispatch('backend/admin/system_config/edit/section/mageos_ai/from_workflows/1');
        $this->assertCompactForm('mageos_ai_services');
    }

    public function testTheAssistantSetupLinkOpensTheOriginalAssistantForm(): void
    {
        $this->requireModule('MagoAssistant_Mago');
        $this->dispatch('backend/admin/system_config/edit/section/mago/from_workflows/1');
        $this->assertCompactForm('mago_general');
    }

    public function testTheProviderFormOutsideWorkflowsStaysUnchanged(): void
    {
        $this->requireModule('MageOS_AiBase');
        $this->dispatch('backend/admin/system_config/edit/section/mageos_ai');
        $this->assertOriginalLayout('mageos_ai_services');
    }

    public function testTheProductVisitsSetupLinkKeepsTheNativeReportsFields(): void
    {
        $this->requireModule('Magento_Reports');
        $this->dispatch('backend/admin/system_config/edit/section/reports/from_workflows/1');
        $this->assertCompactForm('reports_options');
        $html = (string) $this->getResponse()->getBody();
        self::assertStringContainsString('id="reports_options_enabled"', $html);
        self::assertStringContainsString('id="reports_options_product_view_enabled"', $html);
    }

    public function testReportsOutsideWorkflowsKeepsItsOriginalLayout(): void
    {
        $this->requireModule('Magento_Reports');
        $this->dispatch('backend/admin/system_config/edit/section/reports');
        $this->assertOriginalLayout('reports_options');
    }

    public function testTheSetupParameterCannotAffectOtherSections(): void
    {
        $this->dispatch('backend/admin/system_config/edit/section/general/from_workflows/1');
        $this->assertOriginalLayout('general_country');
    }

    public function testSavingProvidersReturnsToTheSameWebsiteAndLayout(): void
    {
        $this->requireModule('MageOS_AiBase');
        $this->saveSettings('mageos_ai/website/1/from_workflows/1');
        $this->assertRedirect(self::stringContains('/section/mageos_ai/'));
        $this->assertRedirect(self::stringContains('/website/1/'));
        $this->assertRedirect(self::stringContains('/from_workflows/1/'));
    }

    public function testSavingAssistantSettingsKeepsTheSetupLayout(): void
    {
        $this->requireModule('MagoAssistant_Mago');
        $this->saveSettings('mago/from_workflows/1');
        $this->assertRedirect(self::stringContains('/from_workflows/1/'));
    }

    public function testSavingReportsFromWorkflowsKeepsTheSetupLayout(): void
    {
        $this->requireModule('Magento_Reports');
        $this->saveSettings('reports/from_workflows/1');
        $this->assertRedirect(self::stringContains('/section/reports/'));
        $this->assertRedirect(self::stringContains('/from_workflows/1/'));
    }

    public function testSavingOutsideWorkflowsDoesNotOptIntoTheSetupLayout(): void
    {
        $this->requireModule('MageOS_AiBase');
        $this->saveSettings('mageos_ai');
        $this->assertRedirect(self::stringContains('/section/mageos_ai/'));
        $this->assertRedirect(self::logicalNot(self::stringContains('from_workflows')));
    }

    public function testSavingOtherSectionsDropsTheSetupParameter(): void
    {
        $this->saveSettings('general/from_workflows/1');
        $this->assertRedirect(self::stringContains('/section/general/'));
        $this->assertRedirect(self::logicalNot(self::stringContains('from_workflows')));
    }

    private function saveSettings(string $path): void
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'groups' => [],
        ]);
        $this->dispatch('backend/admin/system_config/save/section/' . $path);
    }

    private function assertCompactForm(string $fieldset): void
    {
        $html = (string) $this->getResponse()->getBody();
        self::assertTrue(str_contains($html, 'id="' . $fieldset . '"'), 'Missing fieldset ' . $fieldset);
        self::assertTrue(str_contains($html, 'workflows-settings.css'), 'Missing setup styles.');
        self::assertTrue(str_contains($html, 'wf-compact-admin'), 'Missing compact admin layout.');
        self::assertTrue(str_contains($html, 'id="save"'), 'Missing native save button.');
    }

    private function assertOriginalLayout(string $fieldset): void
    {
        $html = (string) $this->getResponse()->getBody();
        self::assertTrue(str_contains($html, 'id="' . $fieldset . '"'), 'Missing fieldset ' . $fieldset);
        self::assertFalse(str_contains($html, 'workflows-settings.css'), 'Expected original configuration form.');
        self::assertFalse(str_contains($html, 'wf-compact-admin'), 'Expected original configuration form.');
    }

    private function requireModule(string $name): void
    {
        if (!$this->_objectManager->get(Manager::class)->isEnabled($name)) {
            self::markTestSkipped('Needs ' . $name);
        }
    }
}
