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
use Magento\Framework\Api\ExtensionAttribute\Config;
use Magento\Framework\Api\ExtensionAttribute\Config\Converter;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\Exception\LocalizedException;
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
        private readonly RootResource $rootResource,
        private readonly Config $attributes
    ) {
    }

    public static function fullAccessConsent(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
    }

    public static function literalId(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $id = (int)$value;
        return $id > 0 && (string)$id === (string)$value ? $id : null;
    }

    /**
     * @param array<string, mixed> $input
     * @throws LocalizedException
     */
    public function checkAttributeInput(int $integrationId, array $input): void
    {
        $fields = [];
        $this->collectAttributes($input, $fields);
        if ($fields !== [] && !$this->isAllowed($integrationId, $this->attributePermissions($fields))) {
            throw new LocalizedException(__('The integration cannot change one of these extension attributes.'));
        }
    }

    /**
     * @param mixed[] $input
     * @param array<string, true> $fields
     */
    private function collectAttributes(array $input, array &$fields): void
    {
        foreach ($input as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (strtolower(str_replace('_', '', (string)$key)) === 'extensionattributes') {
                foreach (array_keys($value) as $field) {
                    $fields[strtolower(str_replace('_', '', (string)$field))] = true;
                }
            }
            $this->collectAttributes($value, $fields);
        }
    }

    /**
     * Nested responses can include attributes from other service contracts.
     *
     * @param array<string, true>|null $fields
     * @return string[]
     */
    public function attributePermissions(?array $fields = null): array
    {
        $permissions = [];
        foreach ($this->attributes->get() as $attributes) {
            foreach ($attributes as $code => $attribute) {
                if ($fields !== null && !isset($fields[strtolower(str_replace('_', '', $code))])) {
                    continue;
                }
                foreach ($attribute[Converter::RESOURCE_PERMISSIONS] ?? [] as $resource) {
                    $permissions[$resource] = true;
                }
            }
        }
        return array_keys($permissions);
    }

    /**
     * @return array<int, string> names of the active ones by ID
     */
    public function getActive(): array
    {
        $names = [];
        $collection = $this->collectionFactory->create()
            ->addFieldToFilter(Integration::STATUS, (string)Integration::STATUS_ACTIVE);
        foreach ($collection as $integration) {
            $names[(int)$integration->getId()] = (string)$integration->getData(Integration::NAME);
        }
        asort($names);
        return $names;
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
