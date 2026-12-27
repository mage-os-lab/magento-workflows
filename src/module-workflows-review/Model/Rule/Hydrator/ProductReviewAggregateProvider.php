<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Model\Rule\Hydrator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Review\Model\Review;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * Conditions on the reviews of a product: reviews_count, and rating_percent as the
 * average from 0 to 100, missing without a rating. Only approved reviews count.
 *
 * Calculated from the reviews and not from review_entity_summary, which can be
 * behind. Nothing tells which store a condition is about, so a review counts even
 * if only some stores show it.
 */
class ProductReviewAggregateProvider implements AggregateProviderInterface
{
    private const PRODUCT_ENTITY_TYPE_ID = 1;

    private const ATTRIBUTE_METADATA = [
        'reviews_count' => ['label' => 'Reviews: Approved Count', 'input_type' => 'numeric'],
        'rating_percent' => ['label' => 'Reviews: Approved Rating Percent', 'input_type' => 'numeric'],
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        return self::ATTRIBUTE_METADATA;
    }

    /**
     * @return array{reviews_count: int, rating_percent?: float}
     */
    public function getAggregates(int $productId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(['review' => $this->resourceConnection->getTableName('review')], [
                    'reviews_count' => new Expression('COUNT(DISTINCT review.review_id)'),
                    'rating_percent' => new Expression('AVG(vote.percent)'),
                ])
                ->joinLeft(
                    ['vote' => $this->resourceConnection->getTableName('rating_option_vote')],
                    'vote.review_id = review.review_id',
                    []
                )
                ->where('review.entity_pk_value = ?', $productId)
                ->where('review.entity_id = ?', self::PRODUCT_ENTITY_TYPE_ID)
                ->where('review.status_id = ?', Review::STATUS_APPROVED)
        );

        return ['reviews_count' => (int) $row['reviews_count']]
            + ($row['rating_percent'] === null ? [] : ['rating_percent' => (float) $row['rating_percent']]);
    }
}
