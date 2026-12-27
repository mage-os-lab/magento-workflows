<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * Check again on POST. The assistant or skill can be switched off while the editor is open.
 */
class ScenarioConfig implements EditorConfigProviderInterface
{
    public const RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly RepositoryInterface $config,
        private readonly Assistant $assistant,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        if (!$this->isAllowed()) {
            return [];
        }
        return [
            'endpoints' => ['testCases' => $this->url->getUrl('mageos_workflows_mago/scenarios/generate')],
            'notices' => ['testAssistant' => $this->config->getAssistantName()],
        ];
    }

    /**
     * Both testing and sending an AI request need permission.
     */
    public function isAllowed(): bool
    {
        return $this->authorization->isAllowed(self::RESOURCE)
            && $this->authorization->isAllowed(Workflows::VIEW)
            && $this->authorization->isAllowed(Workflows::MANAGE)
            && $this->authorization->isAllowed(Workflows::ASSISTANT)
            && $this->authorization->isAllowed('MageOS_Workflows::action_ai')
            && $this->config->isEnabled()
            && $this->assistant->hasSkill()
            && $this->assistant->isConfigured();
    }
}
