<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class WorkflowHomeTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /** @var string */
    protected $uri = 'backend/mageos_workflows/workflow/index';

    /** @var string */
    protected $resource = 'MageOS_Workflows::view';

    public function testTheFirstVisitHasExamplesAndNoPauseAction(): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('Your first workflow', $body);
        self::assertStringContainsString('Start from a template', $body);
        self::assertStringContainsString('images/guide/condition.webp', $body);
        self::assertStringNotContainsString('wf-home__pause', $body);
        self::assertStringNotContainsString('class="wf-activity"', $body);
    }

    public function testTheListOffersDirectLinksAndLeavesPausingBehindConfirmation(): void
    {
        $this->insertWorkflowRow([]);
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('wf-home__button--primary', $body);
        self::assertStringContainsString('Browse templates', $body);
        self::assertStringContainsString('wf-home__pause', $body);
        self::assertStringContainsString('Pause all workflows?', html_entity_decode($body, ENT_QUOTES));
        self::assertStringContainsString('mageos-workflow-import-file', $body);
        self::assertStringContainsString('class="wf-activity"', $body);
        self::assertStringNotContainsString('id="wf-first-heading"', $body);
    }

    public function testAViewerCanFindRunsAndInstructionsButCannotChangeTheShop(): void
    {
        $this->insertWorkflowRow([]);
        $acl = $this->om()->get(Builder::class)->getAcl();
        foreach (['enable', 'manual_run', 'manage', 'secrets'] as $permission) {
            $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_Workflows::' . $permission);
        }
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('wf-home__readonly', $body);
        self::assertStringContainsString('Run history', $body);
        self::assertStringContainsString('How workflows work', $body);
        foreach (['wf-home__button', 'wf-home__more', 'mageos-workflow-import-file', 'wf-guide-mago'] as $control) {
            self::assertStringNotContainsString($control, $body);
        }
    }
}
