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
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data\InventoryPreview;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data\ProductVisitsPreview;

/**
 * Load no reports when opening the editor. Only offer the link to eligible staff.
 */
class ReportConfig implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $acl,
        private readonly ActionPool $actions
    ) {
    }

    public function getConfig(): array
    {
        $links = [];
        foreach ([
            'inventoryPreview' => InventoryPreview::class,
            'productVisitsPreview' => ProductVisitsPreview::class,
        ] as $route => $controller) {
            if ($controller::isAvailable($this->acl) && $this->actions->has($controller::ACTION)) {
                $links[$route] = $this->url->getUrl('mageos_workflows/data/' . $route);
            }
        }
        return $links ? ['endpoints' => $links] : [];
    }
}
