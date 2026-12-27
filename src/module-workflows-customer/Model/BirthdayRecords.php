<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\BatchStartCheckInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * Customers with a date of birth for customer.birthday_upcoming
 */
class BirthdayRecords extends AbstractTriggerRecords implements BatchStartCheckInterface
{
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    /**
     * @inheritDoc
     */
    public function getObstacle(int $entityId): ?string
    {
        return $this->getObstacles([$entityId])[$entityId] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function getObstacles(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }
        $missing = $this->getConnection()->select()
            ->from($this->resourceConnection->getTableName('customer_entity'), ['entity_id'])
            ->where('entity_id IN (?)', $entityIds)
            ->where('dob IS NULL');

        return array_fill_keys(
            $this->getConnection()->fetchCol($missing),
            (string) __('This customer hasn\'t entered a date of birth.')
        );
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('customer_entity')],
                ['entity_id', 'dob']
            )
            ->where('main.dob IS NOT NULL')
            ->order('main.entity_id DESC');
    }

    public function getRecordType(): string
    {
        return 'customer';
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getHint(array $row): string
    {
        $formats = $this->formats->get(0);

        return (string) __('Born on %1', $formats->formatDate($formats->parseDate($row['dob']), 'long'));
    }

    protected function getPayload(array $row): array
    {
        return [];
    }
}
