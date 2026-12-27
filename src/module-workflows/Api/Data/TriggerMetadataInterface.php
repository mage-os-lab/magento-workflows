<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * One entry of GET /V1/workflows/meta/triggers: a declared async-event
 * trigger, for the canvas palette trigger section (grouped) and trigger picker.
 * Projects a TriggerRegistry record.
 *
 * @api
 */
interface TriggerMetadataInterface
{
    /**
     * Async event name, e.g. "sales.order.created"
     *
     * @return string
     */
    public function getEvent(): string;

    /**
     * Workflow entity type the payload represents, e.g. "sales_order"
     *
     * @return string
     */
    public function getEntity(): string;

    /**
     * Merchant-facing label
     *
     * @return string
     */
    public function getLabel(): string;

    /**
     * Optional grouping bucket for the palette, or null.
     *
     * @return string|null
     */
    public function getGroup(): ?string;

    /**
     * One sentence that says when the trigger fires, or null
     *
     * @return string|null
     */
    public function getDescription(): ?string;

    /**
     * False when no installed module delivers this event
     *
     * @return bool
     */
    public function isAvailable(): bool;
}
