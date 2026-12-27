<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * One entry of GET /V1/workflows/meta/entity-types: a workflow entity type
 * for config-panel selects and the trigger picker.
 *
 * @api
 */
interface EntityTypeMetadataInterface
{
    /**
     * Stable entity type code, e.g. "sales_order"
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
}
