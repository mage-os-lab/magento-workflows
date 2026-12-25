<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use MageOS\Tags\Api\TagListInterface;
use MageOS\Tags\Model\ResourceModel\Tag\CollectionFactory;

class TagList implements TagListInterface
{
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getList(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setOrder('name', 'ASC');

        return array_map(static fn (array $row): TagUsage => new TagUsage(
            (string) $row['name'],
            (int) $row['orders'],
            (int) $row['customers'],
            (int) $row['products']
        ), $collection->getData());
    }
}
