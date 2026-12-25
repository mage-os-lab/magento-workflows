<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\ObjectManagerInterface;
use Magento\Rule\Model\Condition\AbstractCondition;

/**
 * The condition for a single field of a record type, by the code of the type. With this,
 * one module can offer conditions of another one that may not be installed: conditions
 * for products in an order, for example, need the catalog module.
 */
class ConditionLeafPool
{
    /**
     * The ObjectManager is used directly for the same reason as
     * ConditionCombinePool: leaf class names are dynamic data from the DI
     * map, mirroring \Magento\Rule\Model\ConditionFactory.
     *
     * @param array<string, string> $leaves entity_type => leaf condition class name
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly array $leaves = []
    ) {
    }

    /**
     * Leaf condition class name for the entity type, null when no domain
     * pack has registered one.
     */
    public function getLeafClass(string $entityType): ?string
    {
        return $this->leaves[$entityType] ?? null;
    }

    /**
     * Create a fresh leaf condition for the entity type, null when
     * unregistered. Always a new instance: conditions are stateful.
     *
     * @throws \InvalidArgumentException when the registered class is not a condition
     */
    public function createLeaf(string $entityType): ?AbstractCondition
    {
        $class = $this->getLeafClass($entityType);
        if ($class === null) {
            return null;
        }
        $leaf = $this->objectManager->create($class);
        if (!$leaf instanceof AbstractCondition) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Workflow condition leaf "%s" for entity type "%s" must extend %s',
                    $class,
                    $entityType,
                    AbstractCondition::class
                )
            );
        }
        return $leaf;
    }
}
