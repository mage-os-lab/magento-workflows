<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Review;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Review\Model\ResourceModel\Review\CollectionFactory;
use Magento\Review\Model\Review;
use Magento\Review\Model\Review\SummaryFactory;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsReview\Action\Review\SetStatus;

/**
 * @magentoDbIsolation enabled
 */
class SetStatusTest extends ActionTestCase
{
    /**
     * @magentoDataFixture Magento/Review/_files/product_review_with_rating.php
     */
    public function testARejectedReviewNoLongerCounts(): void
    {
        $productId = (int)$this->resolve(ProductRepositoryInterface::class)->get('simple')->getId();
        /** @var Review $review */
        $review = $this->resolve(CollectionFactory::class)->create()
            ->addEntityFilter('product', $productId)
            ->getFirstItem();
        $review->aggregate();
        $before = $this->reviews($productId);
        $this->assertGreaterThan(0, $before);

        $result = $this->resolve(SetStatus::class)->execute(
            $this->buildContext($productId, 1, 's1', 'review', ['review_id' => $review->getId()]),
            ['status' => 'not_approved']
        );

        $this->assertTrue($result->isSuccess(), $result->getError() ?? '');
        $this->assertSame($before - 1, $this->reviews($productId));
    }

    private function reviews(int $productId): int
    {
        return (int)$this->resolve(SummaryFactory::class)->create()->setStoreId(1)->load($productId)->getReviewsCount();
    }
}
