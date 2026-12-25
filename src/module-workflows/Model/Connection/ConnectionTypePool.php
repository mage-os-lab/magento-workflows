<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use MageOS\Workflows\Api\ConnectionTypeInterface;

/**
 * The services a merchant can connect, filled by the packages through di.xml.
 */
class ConnectionTypePool
{
    /**
     * @param ConnectionTypeInterface[] $types code => instance
     */
    public function __construct(
        private readonly array $types = []
    ) {
        foreach ($this->types as $code => $type) {
            if (!$type instanceof ConnectionTypeInterface) {
                throw new \InvalidArgumentException(
                    sprintf('Workflow connection type "%s" must implement %s', $code, ConnectionTypeInterface::class)
                );
            }
        }
    }

    public function get(string $code): ?ConnectionTypeInterface
    {
        return $this->types[$code] ?? null;
    }

    /**
     * @return ConnectionTypeInterface[] code => instance
     */
    public function getAll(): array
    {
        return $this->types;
    }
}
