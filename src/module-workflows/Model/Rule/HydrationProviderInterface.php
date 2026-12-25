<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Framework\DataObject;

/**
 * Loads the record behind an event, when a condition needs a field the event doesn't have
 * (docs/06-conditions.md). Each record is loaded once. With $fresh it is loaded again, for
 * conditions after a delay.
 *
 * The KEY_* constants name what ConditionEvaluator adds to the data that is checked, so that each
 * condition finds this provider. Conditions that go on to another record, such as the customer of
 * an order, pass them on with its type and ID.
 */
interface HydrationProviderInterface
{
    /**
     * Data keys carried on validated DataObject models (see class docblock)
     */
    public const KEY_PROVIDER = '__hydration_provider';
    public const KEY_ENTITY_TYPE = '__entity_type';
    public const KEY_ENTITY_ID = '__entity_id';
    public const KEY_FRESH = '__hydration_fresh';

    /**
     * The run itself, for conditions on any of its values
     */
    public const KEY_CONTEXT = '__execution_context';

    /**
     * Canonical workflow entity type codes
     */
    public const TYPE_ORDER = 'sales_order';
    public const TYPE_CUSTOMER = 'customer';
    public const TYPE_PRODUCT = 'catalog_product';
    public const TYPE_QUOTE = 'quote';

    /**
     * Load an entity as a flat DataObject (EAV/custom/extension attributes
     * merged to top level), or null when it no longer exists.
     *
     * @param bool $fresh bypass the identity map and force a repository re-read
     */
    public function getEntity(string $entityType, int $entityId, bool $fresh = false): ?DataObject;

    /**
     * Whether records of this type can be loaded at all. If so, null from
     * getEntity() means that the record is gone.
     */
    public function canLoad(string $entityType): bool;
}
