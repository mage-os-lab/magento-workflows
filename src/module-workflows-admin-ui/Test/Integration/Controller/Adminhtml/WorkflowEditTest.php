<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Module\Manager;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * There is one place to edit a workflow: the visual editor, or the form without it
 *
 * @magentoAppArea adminhtml
 */
class WorkflowEditTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/edit';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->_objectManager->get(Manager::class)->isEnabled('MageOS_WorkflowsCanvas')) {
            self::markTestSkipped('Needs the visual editor');
        }
    }

    public function testAnOldLinkToTheFormOpensTheEditor(): void
    {
        $this->dispatch($this->uri . '/workflow_id/7');
        $this->assertRedirect(self::stringContains('mageos_workflows_canvas/canvas/edit/workflow_id/7/'));
    }

    public function testANewWorkflowOpensInTheEditor(): void
    {
        $this->dispatch('backend/mageos_workflows/workflow/new/entity_type/customer');
        $this->assertRedirect(self::stringContains('mageos_workflows_canvas/canvas/edit/entity_type/customer/'));
    }
}
