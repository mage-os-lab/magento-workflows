<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Unit\Stub;

use MageOS\WorkflowsWebapi\Model\Integrations;

/**
 * "Orders" (1) may comment on and read orders, "Everything" (2) may do everything.
 */
class IntegrationsStub extends Integrations
{
    public int $refreshed = 0;

    public function __construct()
    {
    }

    public function attributePermissions(?array $fields = null): array
    {
        return ['Magento_CatalogInventory::cataloginventory'];
    }

    public function getActive(): array
    {
        return [1 => 'Orders', 2 => 'Everything', 3 => 'Nothing'];
    }

    public function hasFullAccess(int $integrationId): bool
    {
        return $integrationId === 2;
    }

    public function isAllowed(int $integrationId, array $resources): bool
    {
        if ($resources === $this->attributePermissions()) {
            return $integrationId === 2;
        }
        return $integrationId !== 3;
    }

    public function refresh(): void
    {
        $this->refreshed++;
    }
}
