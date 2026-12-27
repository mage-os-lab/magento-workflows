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
use MageOS\Workflows\Model\DryRun\EmailPreview;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

/**
 * Lets the editor show an email and send a test, for whoever may do that
 */
class EmailConfig implements EditorConfigProviderInterface
{
    private const ENDPOINTS = [
        'emailPreview' => Data\EmailPreview::ADMIN_RESOURCE,
        'emailTest' => Data\EmailTest::ADMIN_RESOURCE,
    ];

    public function __construct(
        private readonly EmailPreview $preview,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $endpoints = [];
        foreach (self::ENDPOINTS as $name => $resource) {
            if ($this->authorization->isAllowed($resource)) {
                $endpoints[$name] = $this->url->getUrl('mageos_workflows/data/' . $name);
            }
        }
        if (Data\MyEmail::isAvailable($this->authorization)) {
            $endpoints['myEmail'] = $this->url->getUrl('mageos_workflows/data/myEmail');
        }
        return ['endpoints' => $endpoints, 'emailActions' => $this->preview->getActionCodes()];
    }
}
