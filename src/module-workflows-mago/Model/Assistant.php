<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\Auth\Session;
use MagoAssistant\Mago\Service\Ai\Client;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;

/**
 * Check the current user's Workflows skill and the service selected for chat.
 */
class Assistant
{
    /** @var bool|null */
    private ?bool $configured = null;

    /**
     * @param Session $session
     * @param PermissionChecker $permissions
     * @param Client $client
     */
    public function __construct(
        private readonly Session $session,
        private readonly PermissionChecker $permissions,
        private readonly Client $client
    ) {
    }

    /**
     * An administrator can turn off an individual skill in MAGO, independently of Magento roles.
     *
     * @return bool
     */
    public function hasSkill(): bool
    {
        $userId = (int) $this->session->getUser()?->getId();

        return $userId > 0 && $this->permissions->isAllowed($userId, Workflows::NAME);
    }

    /**
     * Resolve the configured local client once. No test message or provider request is needed.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        if ($this->configured === null) {
            try {
                $this->client->resolve();
                $this->configured = true;
            } catch (\Exception) {
                // A missing or invalid chat service must not prevent using workflows without it.
                $this->configured = false;
            }
        }

        return $this->configured;
    }
}
