<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\DataProvider;

use Magento\Ui\DataProvider\Modifier\ModifierInterface;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagNames;
use MageOS\Tags\Plugin\GridCollectionPlugin;

/**
 * Tags in the list of products, one query per page
 */
class ProductTagsModifier implements ModifierInterface
{
    public function __construct(
        private readonly Tag $tag
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function modifyData(array $data): array
    {
        $ids = array_map('intval', array_column($data['items'] ?? [], 'entity_id'));
        $tags = $ids === [] ? [] : $this->tag->getOfRecords(RecordType::Product, $ids);
        foreach ($data['items'] ?? [] as $index => $item) {
            $data['items'][$index][GridCollectionPlugin::FIELD] = implode(
                TagNames::SEPARATOR,
                $tags[(int) ($item['entity_id'] ?? 0)] ?? []
            );
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function modifyMeta(array $meta): array
    {
        return $meta;
    }
}
