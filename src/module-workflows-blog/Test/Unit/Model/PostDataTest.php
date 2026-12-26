<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Test\Unit\Model;

use Magento\Framework\DataObject;
use MageOS\Blog\Model\Url\Permalink;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\WorkflowsBlog\Model\PostData;
use PHPUnit\Framework\TestCase;

class PostDataTest extends TestCase
{
    /**
     * Store views 2 and 3 are in the second website
     */
    public function testAPostInSeveralWebsitesRunsTheWorkflowsOfAllOfThem(): void
    {
        $stores = new class () extends StubStoreManager {
            public function getStore($storeId = null)
            {
                return new DataObject(['website_id' => $storeId > 1 ? 2 : $storeId]);
            }
        };
        $permalink = (new \ReflectionClass(Permalink::class))->newInstanceWithoutConstructor();
        foreach ([[['1'], 1], [['2', '3'], 2], [['1', '3'], 0], [['0'], 0], [[], 0]] as [$storeIds, $expected]) {
            $database = new RecordingResourceConnection();
            $database->answers = [$storeIds];
            $this->assertSame($expected, (new PostData($database, $stores, $permalink))->getWorkflowStoreId(5));
        }
    }
}
