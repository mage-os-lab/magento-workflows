<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * An action in GET /V1/workflows/meta/actions. The form is a JSON string, because its fields can
 * have any shape.
 *
 * Every method needs a @return annotation, otherwise the REST endpoint fails.
 *
 * @api
 */
interface ActionMetadataItemInterface
{
    /**
     * Stable action code, e.g. "order.add_comment"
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
     * What the action does in one sentence; '' when it has none
     *
     * @return string
     */
    public function getDescription(): string;

    /**
     * Sales / Customer / Catalog / Marketing / Notify / Flow
     *
     * @return string
     */
    public function getGroup(): string;

    /**
     * Entity types this action applies to; empty = all
     *
     * @return string[]
     */
    public function getApplicableEntities(): array;

    /**
     * getConfigForm() field definitions, JSON-encoded.
     *
     * @return string
     */
    public function getConfigForm(): string;

    /**
     * What later steps can use of this action's result, JSON-encoded: {"field": "Label"}
     *
     * @return string
     */
    public function getOutputFields(): string;

    /**
     * ACL resource gating authoring of this action, or null for the base ACL.
     *
     * @return string|null
     */
    public function getAclResource(): ?string;
}
