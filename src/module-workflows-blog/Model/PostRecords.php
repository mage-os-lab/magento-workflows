<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use MageOS\Workflows\Api\RecentEntityProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\WorkflowsBlog\Model\Lookup\PostLookup;

/**
 * The record type "blog post", for runs and for the list of records to test with
 */
class PostRecords implements EntityHydratorInterface, RecentEntityProviderInterface
{
    public function __construct(
        private readonly PostData $postData,
        private readonly PostLookup $postLookup,
        private readonly DataObjectFactory $dataObjectFactory
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $post = $this->postData->getPost($entityId);

        return $post === null ? null : $this->dataObjectFactory->create(['data' => $post]);
    }

    public function getEntityType(): string
    {
        return PostData::ENTITY_TYPE;
    }

    public function getRecent(int $limit): array
    {
        return $this->postLookup->search('', $limit);
    }
}
