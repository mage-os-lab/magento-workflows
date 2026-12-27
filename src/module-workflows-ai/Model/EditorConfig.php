<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;

/**
 * With an AI provider the editor offers to describe a workflow in your own words. Without one it says what is missing.
 */
class EditorConfig implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly Provider $provider,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::manage')) {
            return [];
        }
        $hint = $this->provider->getSetupHint();
        if ($hint === '') {
            return ['endpoints' => ['aiDraft' => $this->url->getUrl('mageos_workflows_ai/workflow/draft')]];
        }

        return ['notices' => ['ai' => $hint]] + ($this->authorization->isAllowed('MageOS_AiBase::configuration')
            ? ['endpoints' => ['aiSetup' => $this->url->getUrl(
                'adminhtml/system_config/edit',
                ['section' => 'mageos_ai']
            )]]
            : []);
    }
}
