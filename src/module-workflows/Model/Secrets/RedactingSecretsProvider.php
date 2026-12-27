<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use MageOS\Workflows\Model\Variable\SecretsProviderInterface;

/**
 * Returns ***name*** instead of a secret, so that tests never show or log one. A secret that
 * doesn't exist stays empty, as in a real run.
 *
 * Used by VariableResolverForDryRun in di.xml. Saving, deleting and listing work as usual.
 */
class RedactingSecretsProvider implements SecretsProviderInterface
{
    public function __construct(
        private readonly SecretsProviderInterface $provider
    ) {
    }

    public function get(string $key): ?string
    {
        return $this->provider->get($key) !== null ? '***' . $key . '***' : null;
    }

    public function set(string $key, string $value): void
    {
        $this->provider->set($key, $value);
    }

    public function delete(string $key): void
    {
        $this->provider->delete($key);
    }

    /**
     * @inheritDoc
     */
    public function listKeys(): array
    {
        return $this->provider->listKeys();
    }
}
