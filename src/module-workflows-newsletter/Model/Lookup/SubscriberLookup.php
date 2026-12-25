<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Newsletter subscribers by email
 */
class SubscriberLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('newsletter_subscriber')],
            ['subscriber_id', 'subscriber_email']
        );
    }

    protected function getIdField(): string
    {
        return 'subscriber_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.subscriber_email LIKE ?', $this->startsWith($query));
    }

    protected function getLabel(array $row): string
    {
        return (string) $row['subscriber_email'];
    }
}
