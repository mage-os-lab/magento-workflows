<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Reviews with their stars, for the test of a workflow. It runs for the reviewed product.
 */
class ReviewRecords extends AbstractTriggerRecords
{
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly ReviewPayload $reviewPayload,
        private readonly bool $isStatusChange = false
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        $connection = $this->getConnection();
        $rating = $connection->select()
            ->from(
                ['vote' => $this->resourceConnection->getTableName('rating_option_vote')],
                [new \Zend_Db_Expr('ROUND(AVG(vote.value), 1)')]
            )
            ->where('vote.review_id = main.review_id');

        return $connection->select()
            ->from(['main' => $this->resourceConnection->getTableName('review')], [
                'review_id', 'entity_pk_value', 'status_id', 'rating' => new \Zend_Db_Expr('(' . $rating . ')'),
            ])
            ->join(
                ['type' => $this->resourceConnection->getTableName('review_entity')],
                'type.entity_id = main.entity_id AND type.entity_code = \'product\'',
                []
            )
            ->join(
                ['detail' => $this->resourceConnection->getTableName('review_detail')],
                'detail.review_id = main.review_id',
                ['title', 'detail', 'nickname', 'customer_id', 'store_id']
            )
            ->order('main.review_id DESC');
    }

    public function getRecordType(): string
    {
        return 'catalog_product';
    }

    protected function getRecordField(): string
    {
        return 'entity_pk_value';
    }

    protected function getSearchFields(): array
    {
        return ['detail.title', 'detail.nickname'];
    }

    protected function getHint(array $row): string
    {
        $stars = (float) $row['rating'];

        return (string) match (true) {
            $stars <= 0 => __('By %1', $row['nickname']),
            $stars === 1.0 => __('1 star, by %1', $row['nickname']),
            default => __('%1 stars, by %2', $stars, $row['nickname']),
        };
    }

    protected function getPayload(array $row): array
    {
        return [
            'review_id' => (int) $row['review_id'],
            'review_title' => (string) $row['title'],
            'review_text' => (string) $row['detail'],
            'review_nickname' => (string) $row['nickname'],
            'rating' => $row['rating'] === null ? null : (float) $row['rating'],
            'customer_id' => (int) $row['customer_id'],
            'store_id' => (int) $row['store_id'],
        ] + ($this->isStatusChange ? [
            'to_status' => (int) $row['status_id'],
            'to_status_label' => $this->reviewPayload->getStatusLabel((int) $row['status_id']),
        ] : []);
    }
}
