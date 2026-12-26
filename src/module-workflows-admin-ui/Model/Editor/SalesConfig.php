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
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data\SalesPreview;

/**
 * Load no reports when opening the editor. Only offer the link to eligible staff.
 */
class SalesConfig implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $acl,
        private readonly ActionPool $actions
    ) {
    }

    public function getConfig(): array
    {
        if (!SalesPreview::isAvailable($this->acl) || !$this->actions->has(SalesPreview::ACTION)) {
            return [];
        }
        return ['endpoints' => ['salesPreview' => $this->url->getUrl('mageos_workflows/data/salesPreview')]];
    }
}
