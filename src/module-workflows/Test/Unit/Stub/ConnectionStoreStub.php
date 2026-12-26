<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;

/**
 * Connections in memory, neither encrypted nor stored.
 */
class ConnectionStoreStub extends ConnectionStore
{
    /** @var array<string, array{type: string, value: string, details: array<string, string>}> */
    public array $rows = [];

    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod
    public function __construct()
    {
    }

    public function hasType(string $type): bool
    {
        return in_array($type, array_column($this->rows, 'type'), true);
    }

    public function getList(?string $type = null): array
    {
        ksort($this->rows);
        $connections = [];
        foreach ($this->rows as $name => $row) {
            if ($type === null || $row['type'] === $type) {
                $connections[$name] = new Connection((string) $name, $row['type'], $row['details']);
            }
        }
        return $connections;
    }

    public function getValue(string $name, string $type): ?string
    {
        return ($this->rows[$name]['type'] ?? null) === $type ? $this->rows[$name]['value'] : null;
    }

    public function save(string $name, string $type, string $value, array $details = []): void
    {
        $this->rows[$name] = ['type' => $type, 'value' => $value, 'details' => $details];
    }

    public function delete(string $name): void
    {
        unset($this->rows[$name]);
    }
}
