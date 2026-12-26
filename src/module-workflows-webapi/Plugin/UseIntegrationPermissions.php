<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Plugin;

use Magento\Framework\AuthorizationInterface;
use MageOS\WorkflowsWebapi\Model\ActingIntegration;
use MageOS\WorkflowsWebapi\Model\Integrations;
use MageOS\WorkflowsWebapi\Model\OwnerPermissionInterface;

/**
 * Services ask for more permissions than their route names, for example before
 * they change the design of a product. Both the integration and the workflow
 * owner need them, whoever is logged in.
 */
class UseIntegrationPermissions
{
    public function __construct(
        private readonly ActingIntegration $acting,
        private readonly Integrations $integrations,
        private readonly OwnerPermissionInterface $owner
    ) {
    }

    /**
     * @param AuthorizationInterface $subject
     * @param bool $result
     * @param string $resource
     * @return bool
     */
    public function afterIsAllowed(AuthorizationInterface $subject, $result, $resource)
    {
        $integrationId = $this->acting->getId();
        if ($integrationId === null) {
            return $result;
        }
        return $this->owner->isAllowed((string) $resource)
            && $this->integrations->isAllowed($integrationId, [(string) $resource]);
    }
}
