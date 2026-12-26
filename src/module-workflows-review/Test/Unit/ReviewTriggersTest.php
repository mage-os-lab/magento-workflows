<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Test\Unit;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Review\Model\Review;
use MageOS\WorkflowsReview\Model\ReviewPayload;
use MageOS\WorkflowsReview\Observer\ReviewStatusChangedObserver;
use MageOS\WorkflowsReview\Plugin\ReviewSubmittedPlugin;
use MageOS\WorkflowsReview\Test\Unit\Stub\FakeReview;
use MageOS\WorkflowsReview\Test\Unit\Stub\FakeReviewDb;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class ReviewTriggersTest extends TestCase
{
    private RecordingEventPublisher $publisher;

    private FakeReviewDb $db;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $this->db = new FakeReviewDb();
    }

    private function review(int $status, ?int $origStatus, ?int $entityType = 1, int $productId = 55): FakeReview
    {
        return new FakeReview(21, $status, $origStatus, $entityType, $productId, 'Great product', 'Jane', 2);
    }

    private function submit(FakeReview $review): void
    {
        $plugin = new ReviewSubmittedPlugin(
            $this->publisher,
            new ReviewPayload(new FakeResourceConnection($this->db))
        );
        $this->assertSame($review, $plugin->afterAggregate($review, $review));
    }

    private function save(?FakeReview $review): void
    {
        $observer = new ReviewStatusChangedObserver(
            $this->publisher,
            new ReviewPayload(new FakeResourceConnection($this->db))
        );
        $observer->execute(new Observer(['event' => new Event(['object' => $review])]));
    }

    public function testNewReviewIsPublishedWithItsStars(): void
    {
        $this->db->addVote(21, 55, 80.0);
        $this->db->addVote(21, 55, 100.0);
        $this->db->addVote(22, 55, 20.0);

        $this->submit($this->review(Review::STATUS_PENDING, null));

        $this->assertCount(1, $this->publisher->published);
        $this->assertSame('catalog.product.review_submitted', $this->publisher->published[0]['event']);
        $data = $this->publisher->published[0]['data'];
        $this->assertSame(55, $data['entity_id']);
        $this->assertSame(21, $data['review_id']);
        $this->assertSame('Pending', $data['review_status']);
        $this->assertSame('Great product', $data['review_title']);
        $this->assertSame('Jane', $data['review_nickname']);
        $this->assertSame(4.5, $data['rating']);
        $this->assertSame(2, $data['store_id']);
    }

    public function testReviewWithoutStarsHasNoRating(): void
    {
        $this->submit($this->review(Review::STATUS_APPROVED, null, null));

        $this->assertNull($this->publisher->published[0]['data']['rating']);
    }

    public function testExistingReviewIsNotSubmittedAgain(): void
    {
        $this->submit($this->review(Review::STATUS_APPROVED, Review::STATUS_PENDING));

        $this->assertSame([], $this->publisher->published);
    }

    public function testStatusChangeIsPublishedWithFromAndTo(): void
    {
        $this->save($this->review(Review::STATUS_APPROVED, Review::STATUS_PENDING));

        $this->assertCount(1, $this->publisher->published);
        $this->assertSame('review.status_changed', $this->publisher->published[0]['event']);
        $data = $this->publisher->published[0]['data'];
        $this->assertSame('Pending', $data['from_status_label']);
        $this->assertSame('Approved', $data['to_status_label']);
        $this->assertSame(Review::STATUS_PENDING, $data['from_status']);
        $this->assertSame(Review::STATUS_APPROVED, $data['to_status']);
        $this->assertSame(55, $data['entity_id']);
    }

    public function testNewAndUnchangedReviewsAreNoStatusChange(): void
    {
        $this->save($this->review(Review::STATUS_APPROVED, null));
        $this->save($this->review(Review::STATUS_APPROVED, Review::STATUS_APPROVED));
        $this->save(null);

        $this->assertSame([], $this->publisher->published);
    }

    public function testOnlyProductReviewsCount(): void
    {
        $this->submit($this->review(Review::STATUS_PENDING, null, 2));
        $this->submit($this->review(Review::STATUS_PENDING, null, 1, 0));
        $this->save($this->review(Review::STATUS_APPROVED, Review::STATUS_PENDING, 2));

        $this->assertSame([], $this->publisher->published);
    }
}
