<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * One entry of GET /V1/workflows/meta/relations: the enumerable shape of
 * a registered relation, for the canvas relation picker, the template gallery,
 * and CI linting. Mirrors RelationInterface's metadata (never resolveIds — the
 * endpoint lists, it does not resolve).
 *
 * @api
 */
interface RelationMetadataInterface
{
    /**
     * Stable relation code, e.g. "order.customer_by_email"
     *
     * @return string
     */
    public function getCode(): string;

    /**
     * Merchant-facing label
     *
     * @return string
     */
    public function getLabel(): string;

    /**
     * Source workflow entity type, e.g. "sales_order"
     *
     * @return string
     */
    public function getSourceEntityType(): string;

    /**
     * Target workflow entity type, e.g. "customer"
     *
     * @return string
     */
    public function getTargetEntityType(): string;

    /**
     * "one" | "many"
     *
     * @return string
     */
    public function getCardinality(): string;
}
