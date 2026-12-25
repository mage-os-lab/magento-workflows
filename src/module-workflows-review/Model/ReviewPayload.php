<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Review\Model\Review;

/**
 * The event data of a product review. Workflows run on the reviewed product.
 */
class ReviewPayload
{
    private const STATUS_LABELS = [
        Review::STATUS_APPROVED => 'Approved',
        Review::STATUS_PENDING => 'Pending',
        Review::STATUS_NOT_APPROVED => 'Not Approved',
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, mixed>|null null when it isn't a product review
     */
    public function build(Review $review): ?array
    {
        $productId = (int) $review->getEntityPkValue();
        $entityType = $review->getEntityId();
        // Products are entity type 1. The type can be missing on the model
        if ($productId <= 0 || ($entityType !== null && (int) $entityType !== 1)) {
            return null;
        }

        return [
            'entity_id' => $productId,
            'review_id' => (int) $review->getId(),
            'review_status' => $this->getStatusLabel((int) $review->getStatusId()),
            'review_title' => (string) $review->getTitle(),
            'review_text' => (string) $review->getDetail(),
            'review_nickname' => (string) $review->getNickname(),
            'rating' => $this->getRating((int) $review->getId()),
            'customer_id' => (int) $review->getCustomerId(),
            'store_id' => (int) $review->getStoreId(),
        ];
    }

    public function getStatusLabel(int $status): string
    {
        return self::STATUS_LABELS[$status] ?? (string) $status;
    }

    /**
     * Average stars (1 to 5) over all rating questions
     */
    private function getRating(int $reviewId): ?float
    {
        $connection = $this->resourceConnection->getConnection();
        $values = $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('rating_option_vote'), ['value'])
                ->where('review_id = ?', $reviewId)
        );

        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }
}
