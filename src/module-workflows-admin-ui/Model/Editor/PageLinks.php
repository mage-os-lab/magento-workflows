<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Editor;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow\Import;

/**
 * Tells the editor where the help and the import of files are
 */
class PageLinks implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $endpoints = ['help' => $this->url->getUrl('mageos_workflows/help/index')];
        if ($this->authorization->isAllowed(Import::ADMIN_RESOURCE)) {
            $endpoints['import'] = $this->url->getUrl('mageos_workflows/workflow/import');
        }
        return ['endpoints' => $endpoints];
    }
}
