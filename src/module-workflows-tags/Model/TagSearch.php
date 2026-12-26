<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\NameList;

/**
 * The condition "Tags" as SQL
 */
class TagSearch
{
    private const TYPES = [
        HydrationProviderInterface::TYPE_ORDER => RecordType::Order,
        HydrationProviderInterface::TYPE_CUSTOMER => RecordType::Customer,
        HydrationProviderInterface::TYPE_PRODUCT => RecordType::Product,
    ];

    /**
     * @return RecordType|null null for records without tags
     */
    public function getType(string $entityType): ?RecordType
    {
        return self::TYPES[$entityType] ?? null;
    }

    /**
     * @param string $operator one of NameList
     * @param string[] $names in lower case
     * @param \Closure(string): string $quote
     * @param \Closure(string): string $table adds the table prefix
     */
    public function getCondition(
        RecordType $type,
        string $idColumn,
        string $operator,
        array $names,
        \Closure $quote,
        \Closure $table
    ): string {
        $hasTag = static fn (array $names): string => sprintf(
            '%s IN (SELECT entity_id FROM %s WHERE tag_id IN (SELECT tag_id FROM %s WHERE name_key IN (%s)))',
            $idColumn,
            $table($type->getLinkTable()),
            $table(Tag::TABLE),
            implode(', ', array_map($quote, $names))
        );
        return match ($operator) {
            NameList::ALL => implode(' AND ', array_map(static fn (string $name): string => $hasTag([$name]), $names)),
            NameList::NONE => 'NOT ' . $hasTag($names),
            default => $hasTag($names),
        };
    }
}
