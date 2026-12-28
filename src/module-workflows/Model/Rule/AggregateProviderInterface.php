<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

/**
 * Adds fields to the conditions of a record type that belongs to another package, such as the
 * number of orders to customers. They are calculated when a condition needs them and are never
 * part of an event.
 *
 * Register it in AggregateProviderPool by record type.
 *
 * @api
 */
interface AggregateProviderInterface
{
    /**
     * Attribute metadata for the condition UI/classifier: the code offered as a
     * condition target => its label and workflow input type. The input type is
     * one of the condition-class vocabulary ('numeric', 'date', 'string', ...);
     * it drives getInputType()/getValueElementType() on the target root.
     * A 'select' names its choices with 'options', which is only called when
     * somebody needs them. A 'string' can suggest values the same way. 'help' is a sentence for a
     * label that doesn't say it all.
     *
     * @return array<string, array{label: string, input_type: string, options?: \Closure(): array<int|string, mixed>, help?: string}>
     */
    public function getAttributeMetadata(): array;

    /**
     * Compute the aggregate values for one entity, merged into the hydrated
     * entity data. Absent keys (not null-set) fail toward false: an aggregate
     * with no meaningful value for this entity is omitted so it only matches
     * the negative operators (AbstractWorkflowCondition::validateAttribute()).
     *
     * @return array<string, mixed> aggregate code => value
     */
    public function getAggregates(int $entityId): array;
}
