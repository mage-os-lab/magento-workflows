<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Unit\Controller\Adminhtml;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\WorkflowsCanvas\Controller\Adminhtml\Canvas\Edit;
use MageOS\WorkflowsCanvas\Controller\Adminhtml\Canvas\View;
use MageOS\WorkflowsCanvas\Controller\Adminhtml\Data\ExecutionSteps;
use MageOS\WorkflowsCanvas\Controller\Adminhtml\Run\Cancel;
use MageOS\WorkflowsCanvas\Controller\Adminhtml\Run\Start;
use PHPUnit\Framework\TestCase;

/**
 * Who may open the editor and the viewer. Controllers need a heavy context, so
 * the class is checked, not an instance.
 */
class CanvasAclContractTest extends TestCase
{
    public function testViewerAndReadDataAreGatedByView(): void
    {
        foreach ([View::class, ExecutionSteps::class] as $controller) {
            $this->assertSame(
                'MageOS_Workflows::view',
                $controller::ADMIN_RESOURCE,
                $controller . ' must be gated by the view resource'
            );
        }
    }

    public function testEditorIsGatedByManage(): void
    {
        $this->assertSame('MageOS_Workflows::manage', Edit::ADMIN_RESOURCE);
    }

    public function testRunsAreStartedAndCanceledByPostWithTheirOwnPermission(): void
    {
        foreach ([Start::class, Cancel::class] as $controller) {
            $this->assertSame('MageOS_Workflows::manual_run', $controller::ADMIN_RESOURCE);
            $this->assertTrue(is_a($controller, HttpPostActionInterface::class, true));
            $this->assertFalse(is_a($controller, HttpGetActionInterface::class, true));
        }
    }

    public function testEditorIsGetOnly(): void
    {
        $this->assertTrue(is_a(Edit::class, HttpGetActionInterface::class, true));
    }
}
