<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Authorization\Model\ResourceModel\Role\CollectionFactory as RoleCollectionFactory;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\RootResource;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Integration\Model\Integration;
use Magento\Integration\Model\ResourceModel\Integration\CollectionFactory;

/**
 * The integrations from System > Integrations and what they may do.
 */
class Integrations
{
    private const ANONYMOUS = 'anonymous';

    private int|string|null $loadedRole = null;

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly RoleCollectionFactory $roleCollectionFactory,
        private readonly PolicyInterface $policy,
        private readonly Builder $aclBuilder,
        private readonly RootResource $rootResource
    ) {
    }

    /**
     * @return array<int, string> names of the active ones by ID
     */
    public function getActive(): array
    {
        $names = [];
        $collection = $this->collectionFactory->create()
            ->addFieldToSelect([Integration::ID, Integration::NAME])
            ->addFieldToFilter(Integration::STATUS, (string)Integration::STATUS_ACTIVE);
        foreach ($collection as $integration) {
            $names[(int)$integration->getId()] = (string)$integration->getData(Integration::NAME);
        }
        asort($names);
        return $names;
    }

    /**
     * A running step only needs its own integration. Never fetch the whole list here.
     */
    public function getActiveName(int $integrationId): ?string
    {
        $integration = $this->collectionFactory->create()
            ->addFieldToSelect([Integration::ID, Integration::NAME])
            ->addFieldToFilter(Integration::ID, $integrationId)
            ->addFieldToFilter(Integration::STATUS, (string) Integration::STATUS_ACTIVE)
            ->getFirstItem();

        return $integration->getId() ? (string) $integration->getData(Integration::NAME) : null;
    }

    public function hasFullAccess(int $integrationId): bool
    {
        return $this->isAllowed($integrationId, [$this->rootResource->getId()]);
    }

    /**
     * @param int $integrationId
     * @param string[] $resources
     */
    public function isAllowed(int $integrationId, array $resources): bool
    {
        $roleId = $this->roleCollectionFactory->create()
            ->setUserFilter($integrationId, (string)UserContextInterface::USER_TYPE_INTEGRATION)
            ->getFirstItem()
            ->getId();
        if (!$roleId) {
            return false;
        }
        // Newer versions of Magento only load the rules of the role that is asked for first
        if ($roleId !== $this->loadedRole) {
            $this->refresh();
            $this->loadedRole = $roleId;
        }
        foreach ($resources as $resource) {
            if ($resource !== self::ANONYMOUS && !$this->policy->isAllowed($roleId, $resource)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Read the permissions again: a queue consumer can be older than the last change to them
     */
    public function refresh(): void
    {
        $this->aclBuilder->resetRuntimeAcl();
    }
}
