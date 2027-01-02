<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

/**
 * Remembers whose permissions count while an API call runs.
 */
class ActingIntegration
{
    /** @var array<string, bool> Permissions are reused only while processing this call. */
    private array $permissions = [];

    /** @var int|null */
    private ?int $integrationId = null;

    /**
     * @template T
     * @param int $integrationId
     * @param callable(): T $call
     * @return T
     */
    public function run(int $integrationId, callable $call): mixed
    {
        $previousPermissions = $this->permissions;
        $this->permissions = [];
        $before = $this->integrationId;
        $this->integrationId = $integrationId;
        try {
            return $call();
        } finally {
            $this->permissions = $previousPermissions;
            $this->integrationId = $before;
        }
    }

    public function isAllowed(Integrations $integrations, string $resource): bool
    {
        return $this->integrationId !== null
            && ($this->permissions[$resource] ??= $integrations->isAllowed($this->integrationId, [$resource]));
    }

    public function getId(): ?int
    {
        return $this->integrationId;
    }
}
