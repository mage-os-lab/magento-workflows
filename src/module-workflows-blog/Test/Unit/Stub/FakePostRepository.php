<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Unit\Stub;

use Magento\Framework\Api\SearchCriteriaInterface;
use MageOS\Blog\Api\Data\PostInterface;
use MageOS\Blog\Api\Data\PostSearchResultsInterface;
use MageOS\Blog\Api\PostRepositoryInterface;

/**
 * A repository nobody asks anything
 */
class FakePostRepository implements PostRepositoryInterface
{
    public function save(PostInterface $post): PostInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getById(int $id): PostInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getByUrlKey(string $urlKey, int $storeId): PostInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getList(SearchCriteriaInterface $criteria): PostSearchResultsInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete(PostInterface $post): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteById(int $id): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
