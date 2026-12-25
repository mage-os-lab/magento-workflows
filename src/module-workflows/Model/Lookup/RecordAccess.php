<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lookup;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;

/**
 * Whether the current user may see the records of a type. Without this check,
 * testing a workflow would show customers to somebody who can't open them in
 * the admin.
 */
class RecordAccess
{
    /**
     * @param AuthorizationInterface $authorization
     * @param RoleLocatorInterface $roleLocator
     * @param array<string, string> $resources entity type => permission that shows its records in the admin
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly RoleLocatorInterface $roleLocator,
        private readonly array $resources = []
    ) {
    }

    /**
     * Commands and runs in the background have no user and may see everything.
     *
     * @param string $entityType
     */
    public function isAllowed(string $entityType): bool
    {
        return !isset($this->resources[$entityType]) || $this->hasPermission($this->resources[$entityType]);
    }

    /**
     * The same for something that isn't a record type of its own
     */
    public function hasPermission(string $resource): bool
    {
        return !$this->roleLocator->getAclRoleId() || $this->authorization->isAllowed($resource);
    }

    /**
     * Whether the current user may see the records of every type
     */
    public function isEverythingAllowed(): bool
    {
        return array_filter(array_keys($this->resources), fn (string $type): bool => !$this->isAllowed($type)) === [];
    }

    /**
     * @param string $entityType
     * @throws AuthorizationException
     */
    public function assertAllowed(string $entityType): void
    {
        if (!$this->isAllowed($entityType)) {
            throw new AuthorizationException(__('You don\'t have permission to see these records.'));
        }
    }
}
