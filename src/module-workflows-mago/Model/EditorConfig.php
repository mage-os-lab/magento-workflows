<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * Only the editor reached from the same administrator's chat can pick up the suggested wording.
 */
class EditorConfig implements EditorConfigProviderInterface
{
    /**
     * @param RequestInterface $request
     * @param AuthorizationInterface $authorization
     * @param Session $auth
     * @param RepositoryInterface $config
     * @param DraftRequest $requests
     * @param Assistant $assistant
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly AuthorizationInterface $authorization,
        private readonly Session $auth,
        private readonly RepositoryInterface $config,
        private readonly DraftRequest $requests,
        private readonly Assistant $assistant
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $token = $this->request->getParam('suggestion');
        if (!is_string($token) || $token === ''
            || $this->request->getParam('template') || $this->request->getParam('execution_id')
            || !$this->authorization->isAllowed(Workflows::ASSISTANT)
            || !$this->authorization->isAllowed(Workflows::VIEW)
            || !$this->authorization->isAllowed(Workflows::MANAGE)
            || !$this->config->isEnabled()
            || !$this->assistant->hasSkill()
        ) {
            return [];
        }
        $text = $this->requests->read(
            $token,
            (int) $this->auth->getUser()?->getId(),
            (int) $this->request->getParam('workflow_id') ?: null
        );
        return ['suggestion' => $text === ''
            ? ['error' => (string) __('This suggestion is no longer available. Ask the assistant for a new link.')]
            : ['prompt' => $text, 'source' => $this->config->getAssistantName()]];
    }
}
