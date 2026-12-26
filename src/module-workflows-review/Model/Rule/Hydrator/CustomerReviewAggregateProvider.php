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
 * Conditions on the number of approved reviews of a customer
 */
class CustomerReviewAggregateProvider implements AggregateProviderInterface
{
    private const ATTRIBUTE_METADATA = [
        'reviews_count' => ['label' => 'Reviews: Approved Count', 'input_type' => 'numeric'],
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
     * @return array{reviews_count: int}
     */
    public function getAggregates(int $customerId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return ['reviews_count' => (int) $connection->fetchOne(
            $connection->select()
                ->from(
                    ['detail' => $this->resourceConnection->getTableName('review_detail')],
                    [new Expression('COUNT(*)')]
                )
                ->join(
                    ['review' => $this->resourceConnection->getTableName('review')],
                    'review.review_id = detail.review_id',
                    []
                )
                ->where('detail.customer_id = ?', $customerId)
                ->where('review.status_id = ?', Review::STATUS_APPROVED)
        )];
    }
}
