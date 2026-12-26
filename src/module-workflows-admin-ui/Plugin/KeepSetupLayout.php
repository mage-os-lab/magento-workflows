<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Plugin;

use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Request\Http;
use MageOS\WorkflowsAdminUi\Model\SetupPage;

/**
 * Save Config carries only section, website and store back to the edit form.
 * Add the layout flag to that redirect without changing the route, scope or URL key.
 */
class KeepSetupLayout
{
    public function __construct(
        private readonly Http $request
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{string, array<string, mixed>}|null
     */
    public function beforeSetPath(Redirect $subject, mixed $path, array $params = []): ?array
    {
        if ($path !== 'adminhtml/system_config/edit'
            || $this->request->getFullActionName() !== 'adminhtml_system_config_save'
            || !SetupPage::isRequested($this->request)
        ) {
            return null;
        }
        $params['from_workflows'] = '1';
        return [$path, $params];
    }
}
