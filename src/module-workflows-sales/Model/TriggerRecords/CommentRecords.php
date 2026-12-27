<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Select;

/**
 * Order comments for sales.order.comment_added
 */
class CommentRecords extends AbstractOrderRecords
{
    private const HINT_LENGTH = 60;

    protected function getSelect(): Select
    {
        return $this->select('sales_order_status_history', [
            'parent_id', 'comment', 'status', 'is_customer_notified', 'is_visible_on_front',
        ])->where('main.comment <> ?', '');
    }

    protected function getRecordField(): string
    {
        return 'parent_id';
    }

    protected function getSearchFields(): array
    {
        return ['main.comment'];
    }

    protected function getHint(array $row): string
    {
        $comment = trim((string) preg_replace('/\s+/', ' ', strip_tags($this->clean($row['comment']))));

        return mb_strlen($comment) > self::HINT_LENGTH
            ? mb_substr($comment, 0, self::HINT_LENGTH - 1) . '…'
            : $comment;
    }

    protected function getPayload(array $row): array
    {
        return ['comment' => $this->clean($row['comment'])]
            + $this->pick($row, ['status', 'is_customer_notified', 'is_visible_on_front']);
    }

    /**
     * Without the marker the "Add Order Comment" step leaves in its comments
     */
    private function clean(string $comment): string
    {
        return trim((string) preg_replace('/<!--.*?-->/s', '', $comment));
    }
}
