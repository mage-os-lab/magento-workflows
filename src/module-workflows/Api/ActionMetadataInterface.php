<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Drives admin UI form generation and authoring-time authorization.
 * Implemented by the same class as ActionInterface.
 *
 * @api
 */
interface ActionMetadataInterface
{
    /**
     * Stable action code, e.g. "order.add_comment"
     */
    public function getCode(): string;

    public function getLabel(): string;

    /**
     * Sales / Customer / Catalog / Marketing / Notify / Flow
     */
    public function getGroup(): string;

    /**
     * Entity types this action applies to, e.g. ['sales_order']; empty = all
     *
     * @return string[]
     */
    public function getApplicableEntities(): array;

    /**
     * Declarative field definitions rendered as a dynamicRows fieldset:
     * [['name' => 'comment', 'label' => 'Comment', 'type' => 'textarea', 'required' => true], ...]
     * Supported types: text, textarea, select, multiselect, boolean, integer, secret
     * A text that has to be a number or a variable has 'kind' => 'number', or 'money' for an amount.
     * A field that may contain a stored key has 'secrets' => true. Without it, saving refuses {{ secrets.x }}.
     * What a step is called once somebody has filled in a field or picked one of its options can be
     * its 'step_title', with %1 for the value: 'Set Stock to %1'. Otherwise it's the label of the action.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getConfigForm(): array;

    /**
     * ACL resource gating who may AUTHOR this action into a workflow; null = base manage ACL
     */
    public function getAclResource(): ?string;
}
