<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\View\LayoutInterface;
use MageOS\WorkflowsAdminUi\Model\SetupPage;

/**
 * Keep the original system configuration form, including its scope, authorization and save behavior.
 */
class SettingsLayout implements ObserverInterface
{
    public function __construct(
        private readonly LayoutInterface $layout
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $request = $observer->getEvent()->getRequest();
        if ($request->getParam('section') === 'mageos_workflows' || SetupPage::isRequested($request)) {
            $this->layout->getUpdate()->addHandle('mageos_workflows_settings');
        }
    }
}
