<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Config;

use Magento\Backend\Model\UrlInterface;
use Magento\Config\Model\Config\CommentInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use MageOS\WorkflowsAi\Model\Provider;

/**
 * Link to the provider form without leaving unsaved workflow settings behind.
 */
class ServiceHelp implements CommentInterface
{
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url,
        private readonly Escaper $escaper
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCommentText($elementValue): string
    {
        $help = $this->escaper->escapeHtml(
            __('Used for Generate Text, Ask AI and building a workflow from a description.')
        );
        if (!$this->authorization->isAllowed(Provider::SETUP_RESOURCE)) {
            return $help . ' ' . $this->escaper->escapeHtml(__('Ask your administrator to manage AI providers.'));
        }

        return $help . ' <a href="' . $this->escaper->escapeUrl($this->url->getUrl(Provider::SETUP_PATH))
            . '" target="_blank" rel="noopener noreferrer">'
            . $this->escaper->escapeHtml(__('Manage AI providers (opens in a new tab)')) . '</a>';
    }
}
