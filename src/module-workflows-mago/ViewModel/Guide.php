<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\ViewModel;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsMago\Model\Assistant;
use MageOS\WorkflowsMago\Model\Workflows;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * Offer the guided example only when the merchant can take it all the way to a draft.
 */
class Guide implements ArgumentInterface
{
    /**
     * @param RepositoryInterface $config
     * @param AuthorizationInterface $authorization
     * @param EditorUrl $editor
     * @param Provider $provider
     * @param Assistant $assistant
     */
    public function __construct(
        private readonly RepositoryInterface $config,
        private readonly AuthorizationInterface $authorization,
        private readonly EditorUrl $editor,
        private readonly Provider $provider,
        private readonly Assistant $assistant
    ) {
    }

    /**
     * Return the shop's assistant name if the guide can offer this shortcut.
     *
     * @return string|null
     */
    public function getAssistantName(): ?string
    {
        if (!$this->canAsk()
            || !$this->authorization->isAllowed(Workflows::MANAGE)
            || !$this->editor->hasVisualEditor()
            || !$this->provider->isAvailable()
        ) {
            return null;
        }
        return $this->config->getAssistantName();
    }

    /**
     * Asking about a run needs neither editing rights nor a separate drafting provider.
     *
     * @return string|null
     */
    public function getRunAssistantName(): ?string
    {
        return $this->canAsk() ? $this->config->getAssistantName() : null;
    }

    /**
     * The welcome page can point to the guide only if it has a setup topic for this account.
     *
     * @return string|null
     */
    public function getSetupAssistantName(): ?string
    {
        if (!$this->authorization->isAllowed(Workflows::MANAGE)
            || !$this->authorization->isAllowed('MageOS_Workflows::workflows')
            || !$this->hasAccess()
            || ($this->config->isEnabled() && $this->assistant->isConfigured())
        ) {
            return null;
        }
        if ($this->authorization->isAllowed('MagoAssistant_Mago::config')
            || ($this->authorization->isAllowed(Provider::SETUP_RESOURCE) && !$this->provider->isAvailable())
        ) {
            return $this->config->getAssistantName();
        }
        return null;
    }

    /**
     * Check both the assistant and the workflows area.
     *
     * @return bool
     */
    public function hasAccess(): bool
    {
        return $this->authorization->isAllowed(Workflows::ASSISTANT)
            && $this->authorization->isAllowed(Workflows::VIEW)
            && $this->assistant->hasSkill();
    }

    /**
     * Only offer prompts when chat has a service.
     *
     * @return bool
     */
    private function canAsk(): bool
    {
        return $this->config->isEnabled() && $this->hasAccess() && $this->assistant->isConfigured();
    }
}
