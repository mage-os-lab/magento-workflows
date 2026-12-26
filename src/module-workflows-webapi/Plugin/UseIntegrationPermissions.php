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

/**
 * Services ask for more permissions than their route names, for example before
 * they change the design of a product. During an API call the integration must
 * have them, whoever is logged in.
 */
class UseIntegrationPermissions
{
    public function __construct(
        private readonly ActingIntegration $acting,
        private readonly Integrations $integrations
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
        return $integrationId === null ? $result : $this->integrations->isAllowed($integrationId, [(string)$resource]);
    }
}
