<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Review\Model\Review;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Review/_files/customer_review_with_rating.php
 */
class ReviewConditionsTest extends TestCase
{
    private AdapterInterface $connection;

    /** @var array<string, mixed> row of the review from the fixture */
    private array $review;

    protected function setUp(): void
    {
        $this->connection = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        $this->review = $this->connection->fetchRow(
            'SELECT review.*, detail.customer_id, detail.store_id FROM review JOIN review_detail AS detail USING (review_id)'
        );
        // The fixture answers several rating questions
        $voteId = $this->connection->fetchOne('SELECT MIN(vote_id) FROM rating_option_vote');
        $this->connection->delete('rating_option_vote', ['vote_id <> ?' => $voteId]);
        $this->connection->update('rating_option_vote', ['percent' => 100]);
    }

    public function testCountsApprovedReviewsAndTheirStars(): void
    {
        $this->addReview(Review::STATUS_APPROVED, 60);
        $this->addReview(Review::STATUS_APPROVED, null);
        $this->addReview(Review::STATUS_PENDING, 20);
        $this->addReview(Review::STATUS_NOT_APPROVED, 20);

        $this->assertSame(['reviews_count' => 3, 'rating_percent' => 80.0], $this->ofProduct());
        $this->assertSame(['reviews_count' => 3], $this->ofCustomer());
    }

    /**
     * "Fewer than 3 reviews" has to match a product that has none
     */
    public function testNoApprovedReviewIsZeroReviews(): void
    {
        $this->connection->update('review', ['status_id' => Review::STATUS_PENDING]);

        $this->assertSame(['reviews_count' => 0], $this->ofProduct());
        $this->assertSame(['reviews_count' => 0], $this->ofCustomer());
    }

    private function addReview(int $status, ?int $percent): void
    {
        $this->connection->insert('review', [
            'entity_id' => $this->review['entity_id'],
            'entity_pk_value' => $this->review['entity_pk_value'],
            'status_id' => $status,
        ]);
        $reviewId = $this->connection->lastInsertId();
        $this->connection->insert('review_detail', [
            'review_id' => $reviewId,
            'store_id' => $this->review['store_id'],
            'customer_id' => $this->review['customer_id'],
            'title' => 'Title',
            'detail' => 'Text',
            'nickname' => 'Nickname',
        ]);
        if ($percent !== null) {
            $vote = $this->connection->fetchRow('SELECT * FROM rating_option_vote LIMIT 1');
            unset($vote['vote_id']);
            $this->connection->insert(
                'rating_option_vote',
                ['review_id' => $reviewId, 'percent' => $percent] + $vote
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function ofProduct(): array
    {
        return array_intersect_key(
            $this->pool()->getAggregates('catalog_product', (int) $this->review['entity_pk_value']),
            ['reviews_count' => true, 'rating_percent' => true]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function ofCustomer(): array
    {
        return array_intersect_key(
            $this->pool()->getAggregates('customer', (int) $this->review['customer_id']),
            ['reviews_count' => true]
        );
    }

    private function pool(): AggregateProviderPool
    {
        return Bootstrap::getObjectManager()->get(AggregateProviderPool::class);
    }
}
