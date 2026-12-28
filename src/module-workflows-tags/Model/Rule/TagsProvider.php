<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model\Rule;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagNames;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;
use MageOS\Workflows\Model\Rule\NameList;

/**
 * The condition "Tags", and {{ trigger.tags }}: "VIP, Gift wrap"
 */
class TagsProvider implements AggregateProviderInterface
{
    public const FIELD = 'tags';

    private readonly RecordType $type;

    public function __construct(
        private readonly Tag $tag,
        string $recordType
    ) {
        $this->type = RecordType::from($recordType);
    }

    /**
     * @inheritDoc
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAttributeMetadata(): array
    {
        return [self::FIELD => ['label' => (string) __('Tags'), 'input_type' => NameList::INPUT_TYPE]];
    }

    /**
     * @inheritDoc
     */
    public function getAggregates(int $entityId): array
    {
        $tags = $this->tag->getOfRecords($this->type, [$entityId])[$entityId] ?? [];

        return [self::FIELD => implode(TagNames::SEPARATOR, $tags)];
    }
}
