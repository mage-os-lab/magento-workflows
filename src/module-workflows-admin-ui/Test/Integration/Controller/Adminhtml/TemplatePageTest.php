<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Template\TemplateSummary;

/**
 * The page of a template in shops without the visual editor
 *
 * @magentoAppArea adminhtml
 */
class TemplatePageTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/template/view';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    public function testSaysWhatItDoesWithoutTechnicalNames(): void
    {
        $template = $this->usableTemplate();

        $this->dispatch($this->uri . '/code/' . $template->getCode());

        $page = $this->getResponse()->getBody();
        self::assertStringContainsString('Use this template', $page);
        self::assertStringContainsString('What it does', $page);
        $section = substr($page, (int) strpos($page, 'What it does'), 3000);
        self::assertStringNotContainsString('MageOS_', $section);
        self::assertStringNotContainsString((string) $template->getRequires()['triggers'][0], $section);
    }

    /**
     * @magentoAppIsolation enabled
     */
    public function testTheGallerySaysWhatHasToBeSetUp(): void
    {
        $this->useTemplateRequiringSlack();
        $this->dispatch('backend/mageos_workflows/template/index');

        $page = (string) $this->getResponse()->getBody();
        self::assertStringContainsString('data-ready="no"', $page);
        self::assertStringContainsString('data-start="schedule"', $page);
        self::assertStringContainsString('data-role="ready"', $page);
        self::assertStringContainsString('data-topic="Other"', $page);
        self::assertStringNotContainsString('private-schedule-data', $page);
        self::assertMatchesRegularExpression(
            '~Needs a Slack workspace\. None is connected yet\.\s*<a href="[^"]+/connection/index/[^"]*">Set it up</a>~',
            $this->getResponse()->getBody()
        );
    }

    /**
     * @magentoAppIsolation enabled
     */
    public function testNobodyIsSentToAPageTheyMayNotOpen(): void
    {
        $this->useTemplateRequiringSlack();
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_Workflows::secrets');
        $this->dispatch('backend/mageos_workflows/template/index');

        $page = (string) $this->getResponse()->getBody();
        self::assertStringContainsString('None is connected yet. Ask your administrator to set it up.', $page);
        self::assertStringNotContainsString('/connection/index/', $page);
    }

    /** Exercise the real action and role policy even if a shop has no bundled Slack templates. */
    private function useTemplateRequiringSlack(): void
    {
        if (!$this->_objectManager->get(ModuleManager::class)->isEnabled('MageOS_WorkflowsSlack')) {
            self::markTestSkipped('Needs the package for Slack');
        }
        $source = $this->createStub(TemplateSourceInterface::class);
        $source->method('list')->willReturn([TemplateSummary::fromTemplateNode([
            'code' => 'slack-order-alert',
            'title' => 'Tell the team about an order',
            'description' => 'Post a message when an order arrives.',
            'version' => '1.0.0',
            'requires' => ['actions' => ['notify.slack']],
        ], ['trigger_type' => 'schedule', 'trigger_ref' => 'private-schedule-data'])]);
        $this->_objectManager->addSharedInstance($source, TemplateSourceInterface::class, true);
    }

    private function usableTemplate(): TemplateSummary
    {
        $checker = $this->_objectManager->get(CompatibilityChecker::class);
        foreach ($this->_objectManager->get(TemplateSourceInterface::class)->list() as $summary) {
            if (!empty($summary->getRequires()['triggers']) && $checker->check($summary)->isCompatible()) {
                return $summary;
            }
        }
        self::markTestSkipped('Needs the package with the templates');
    }
}
