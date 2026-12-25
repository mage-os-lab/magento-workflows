<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

use Magento\Framework\DataObject;

/**
 * Says which records belong to another one, such as the customer of an order.
 * Relations are registered in di.xml:
 *
 * <type name="MageOS\Workflows\Model\Relation\RelationPool">
 *     <arguments>
 *         <argument name="relations" xsi:type="array">
 *             <item name="order_customer" xsi:type="object">Vendor\Module\Relation\OrderCustomer</item>
 *         </argument>
 *     </arguments>
 * </type>
 *
 * Always ask RelationContext::resolve(), never resolveIds(): the context remembers the
 * answer, sees to the website and the limit, and turns errors into "nothing related".
 *
 * @api
 */
interface RelationInterface
{
    public const CARDINALITY_ONE = 'one';
    public const CARDINALITY_MANY = 'many';

    /**
     * Stable relation code, e.g. "order_customer"
     */
    public function getCode(): string;

    /**
     * Merchant-facing label, e.g. "the order's customer"
     */
    public function getLabel(): string;

    /**
     * Source workflow entity type, e.g. "sales_order"
     */
    public function getSourceEntityType(): string;

    /**
     * Target workflow entity type, e.g. "customer"
     */
    public function getTargetEntityType(): string;

    /**
     * self::CARDINALITY_ONE | self::CARDINALITY_MANY
     */
    public function getCardinality(): string;

    /**
     * Resolve related target-entity ids for the given source entity.
     * Context-internal: called only by RelationContext (see class docblock).
     *
     * @param DataObject $source flat source-entity data (trigger snapshot or hydrated)
     * @param int|null $websiteId website scope to restrict the lookup to; null = unscoped
     * @return int[] target entity ids; empty when nothing is related
     */
    public function resolveIds(DataObject $source, ?int $websiteId): array;
}
