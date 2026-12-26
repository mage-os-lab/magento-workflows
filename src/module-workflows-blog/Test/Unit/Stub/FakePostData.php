<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Unit\Stub;

use MageOS\WorkflowsBlog\Model\PostData;

/**
 * All posts are in store view 2
 */
class FakePostData extends PostData
{
    public function __construct()
    {
    }

    public function getStoreIds(array $postIds): array
    {
        return array_fill_keys($postIds, 2);
    }

    public function getWorkflowStoreId(int $postId): int
    {
        return 2;
    }

    public function getUrl(string $urlKey, int $storeId): string
    {
        return "https://example.com/store-$storeId/blog/$urlKey";
    }
}
