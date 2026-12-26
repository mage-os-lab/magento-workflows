<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Plugin;

use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagNames;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsTags\Model\Rule\TagsProvider;
use MageOS\WorkflowsTags\Model\TagSearch;

/**
 * "Get data" steps can look for tags, and their records have {{ item.tags }}
 */
class AddTagsToSearch
{
    public function __construct(
        private readonly TagSearch $tagSearch,
        private readonly Tag $tag
    ) {
    }

    /**
     * @param array<string, Field> $fields
     * @return array<string, Field>
     */
    public function afterGetFields(RecordSource $subject, array $fields): array
    {
        $type = $this->tagSearch->getType($subject->getRecordType());
        if ($type === null) {
            return $fields;
        }
        $fields[TagsProvider::FIELD] = Field::names(
            (string) __('Tags'),
            fn (string $operator, array $names, \Closure $quote, \Closure $table): string
                => $this->tagSearch->getCondition($type, 'main.entity_id', $operator, $names, $quote, $table)
        )->addedLater();

        return $fields;
    }

    /**
     * @param array<int, array<string, mixed>> $records by ID
     * @return array<int, array<string, mixed>>
     */
    public function afterComplete(RecordSource $subject, array $records): array
    {
        $type = $this->tagSearch->getType($subject->getRecordType());
        if ($type === null || $records === []) {
            return $records;
        }
        $tags = $this->tag->getOfRecords($type, array_map('intval', array_keys($records)));
        foreach ($records as $id => $record) {
            $records[$id][TagsProvider::FIELD] = implode(TagNames::SEPARATOR, $tags[(int) $id] ?? []);
        }
        return $records;
    }
}
