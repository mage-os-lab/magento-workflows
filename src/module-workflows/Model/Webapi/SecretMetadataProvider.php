<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Webapi;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\SecretMetadataProviderInterface;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;

/**
 * GET /V1/workflows/meta/secrets: exposes secret NAMES
 * only (SecretsProviderInterface::listKeys), never values, and only to people who
 * may use them.
 */
class SecretMetadataProvider implements SecretMetadataProviderInterface
{
    public function __construct(
        private readonly SecretsProviderInterface $secretsProvider,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getSecretNames(): array
    {
        return $this->authorization->isAllowed(SecretReferences::ACL)
            ? array_values($this->secretsProvider->listKeys())
            : [];
    }
}
