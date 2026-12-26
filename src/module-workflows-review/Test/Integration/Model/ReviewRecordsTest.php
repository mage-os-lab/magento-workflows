<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Review\Model\Review;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ReviewRecordsTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Review/_files/customer_review_with_rating.php
     */
    public function testOffersReviewsWithTheirStars(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $review = $objectManager->create(Review::class)->getCollection()->getFirstItem();
        $connection = $objectManager->get(ResourceConnection::class)->getConnection();
        $connection->update('rating_option_vote', ['value' => 2], ['review_id = ?' => $review->getId()]);
        $pool = $objectManager->get(TriggerRecordsPool::class);

        $found = $pool->search('catalog_product', 'catalog.product.review_submitted', '');

        $this->assertCount(1, $found);
        $this->assertSame((int) $review->getEntityPkValue(), $found[0]['id']);
        $this->assertSame('2 stars, by ' . $review->getNickname(), $found[0]['hint']);
        $this->assertSame(2.0, $found[0]['payload']['rating']);
        $this->assertSame($review->getTitle(), $found[0]['payload']['review_title']);
        $this->assertArrayNotHasKey('to_status_label', $found[0]['payload']);

        $changed = $pool->search('catalog_product', 'review.status_changed', $review->getNickname());
        $this->assertSame('Approved', $changed[0]['payload']['to_status_label']);
    }
}
