<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\WorkflowsCustomer\Controller\Adminhtml\Data\Segments;

/** Fetch choices only when a merchant opens the segment field. */
class EditorConfig implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $acl
    ) {
    }

    public function getConfig(): array
    {
        if (!Segments::isAvailable($this->acl)) {
            return [];
        }
        return ['endpoints' => ['segments' => $this->url->getUrl('mageos_workflows/data/segments')]];
    }
}
