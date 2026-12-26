<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Controller\Adminhtml\Execution;

use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution\View;
use PHPUnit\Framework\TestCase;

class ViewTest extends TestCase
{
    /**
     * With secret keys in admin URLs (Magento's default) the link in
     * {{ workflow.run_url }} would otherwise end at the dashboard
     */
    public function testALinkToARunNeedsNoSecretKey(): void
    {
        $defaults = (new \ReflectionClass(View::class))->getDefaultProperties();
        $this->assertSame(['view'], $defaults['_publicActions']);
    }
}
