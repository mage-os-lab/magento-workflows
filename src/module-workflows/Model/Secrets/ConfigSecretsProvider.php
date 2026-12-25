<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;

/**
 * The plain passwords and keys among the stored connections. Definitions
 * reference them as {{ secrets.<key> }}; values are write-only in the UI and
 * never exported.
 */
class ConfigSecretsProvider implements SecretsProviderInterface
{
    public function __construct(
        private readonly ConnectionStore $connectionStore
    ) {
    }

    public function get(string $key): ?string
    {
        return $this->connectionStore->getValue($key, Connection::TYPE_KEY);
    }

    /**
     * @throws LocalizedException when an account of a service has this name
     */
    public function set(string $key, string $value): void
    {
        $this->assertIsNoAccount($key);
        $this->connectionStore->save($key, Connection::TYPE_KEY, $value);
    }

    /**
     * @throws LocalizedException when an account of a service has this name
     */
    public function delete(string $key): void
    {
        $this->assertIsNoAccount($key);
        $this->connectionStore->delete($key);
    }

    /**
     * @inheritDoc
     */
    public function listKeys(): array
    {
        return array_map('strval', array_keys($this->connectionStore->getList(Connection::TYPE_KEY)));
    }

    /**
     * @throws LocalizedException
     */
    private function assertIsNoAccount(string $key): void
    {
        $connection = $this->connectionStore->get($key);
        if ($connection !== null && $connection->type !== Connection::TYPE_KEY) {
            throw new LocalizedException(
                __('"%1" is a connected account. Change it on the page "Connections".', $connection->name)
            );
        }
    }
}
