<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Block\Adminhtml\Workflow\Edit;

use MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow\Edit\DeleteButton;
use PHPUnit\Framework\TestCase;

class DeleteButtonTest extends TestCase
{
    public function testDeletesWithAPostAndSurvivesApostrophes(): void
    {
        $button = new class extends DeleteButton {
            public function __construct()
            {
            }

            public function getWorkflowId(): ?int
            {
                return 7;
            }

            public function getUrl(string $route = '', array $params = []): string
            {
                return '/' . $route . '/workflow_id/' . $params['workflow_id'];
            }
        };

        $this->assertSame(
            'deleteConfirm("Delete this workflow? You can\u0027t undo this.",'
            . ' "/mageos_workflows/workflow/delete/workflow_id/7", {"data": {}});',
            $button->getButtonData()['on_click']
        );
    }
}
