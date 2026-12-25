<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;

/**
 * Loads records for conditions with the hydrators of the packages (di.xml), each record once
 */
class HydrationProvider implements HydrationProviderInterface
{
    /**
     * Identity map: "<type>:<id>" => DataObject|null (null = known missing)
     *
     * @var array<string, DataObject|null>
     */
    private array $entities = [];

    /**
     * @param array<string, EntityHydratorInterface> $hydrators entity_type => hydrator
     */
    public function __construct(
        private readonly array $hydrators = []
    ) {
    }

    /**
     * Forget loaded entities (Magento's ResetAfterRequestInterface contract;
     * the interface itself doesn't exist before 2.4.7)
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
    {
        $this->entities = [];
    }

    public function getEntity(string $entityType, int $entityId, bool $fresh = false): ?DataObject
    {
        if ($entityId <= 0) {
            return null;
        }
        $key = $entityType . ':' . $entityId;
        if (!$fresh && array_key_exists($key, $this->entities)) {
            return $this->entities[$key];
        }

        $hydrator = $this->hydrators[$entityType] ?? null;
        $entity = $hydrator instanceof EntityHydratorInterface
            ? $hydrator->hydrate($entityId)
            : null;

        return $this->entities[$key] = $entity;
    }

    /**
     * @inheritDoc
     */
    public function canLoad(string $entityType): bool
    {
        return ($this->hydrators[$entityType] ?? null) instanceof EntityHydratorInterface;
    }
}
