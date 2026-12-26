<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Model;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The runs and emails of workflows that concern a record. For a customer, these are also the
 * ones about their orders, carts and reviews, and whatever was sent to their address.
 */
class RecordHistory
{
    /** Entity type => table, its ID and its connection. Each table has an index on customer_id. */
    private const OF_CUSTOMER = [
        'sales_order' => ['sales_order', 'entity_id', 'sales'],
        'quote' => ['quote', 'entity_id', 'checkout'],
        'review' => ['review_detail', 'review_id', ResourceConnection::DEFAULT_CONNECTION],
        'newsletter_subscriber' => [
            'newsletter_subscriber',
            'subscriber_id',
            ResourceConnection::DEFAULT_CONNECTION,
        ],
    ];

    /** Of one kind, the newest ones */
    private const MAX_RECORDS = 500;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EntityLookupPool $lookupPool,
        private readonly SentEmails $sentEmails
    ) {
    }

    /**
     * @return int[] newest first
     */
    public function getRunIds(string $entityType, int $entityId, int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $runIds = [];
        foreach ($this->getRecords($entityType, $entityId) as $type => $ids) {
            // One query per kind, each of them reads the index on kind and record
            $runIds[] = $ids === [] ? [] : $connection->fetchCol(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('mageos_workflow_execution'), 'execution_id')
                    ->where('entity_type = ?', $type)
                    ->where('entity_id IN (?)', $ids, \Zend_Db::INT_TYPE)
                    ->where('mode = ?', WorkflowExecutionInterface::MODE_LIVE)
                    ->order('execution_id DESC')
                    ->limit($limit)
            );
        }
        $runIds[] = array_column($this->getEmailsToCustomer($entityType, $entityId, $limit), 'execution_id');
        $runIds = array_unique(array_map('intval', array_merge(...$runIds)));
        rsort($runIds);

        return array_slice($runIds, 0, $limit);
    }

    /**
     * For a customer the ones to their address, for everything else all that its runs sent
     *
     * @return array<int, array<string, mixed>> see SentEmails, newest first
     */
    public function getEmails(string $entityType, int $entityId, int $limit): array
    {
        return $entityType === HydrationProviderInterface::TYPE_CUSTOMER
            ? $this->getEmailsToCustomer($entityType, $entityId, $limit)
            : $this->sentEmails->getOfRecord($entityType, $entityId, $limit);
    }

    /**
     * When an order came in or a customer signed up (UTC), null for others
     */
    public function getCreatedAt(string $entityType, int $entityId): ?string
    {
        $connectionName = $entityType === 'sales_order' ? 'sales' : ResourceConnection::DEFAULT_CONNECTION;
        $table = ['sales_order' => 'sales_order', 'customer' => 'customer_entity'][$entityType] ?? null;
        if ($table === null) {
            return null;
        }
        $connection = $this->resourceConnection->getConnection($connectionName);

        return $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName($table, $connectionName), 'created_at')
                ->where('entity_id = ?', $entityId)
        ) ?: null;
    }

    /**
     * @return array<int, array<string, mixed>> see SentEmails
     */
    private function getEmailsToCustomer(string $entityType, int $entityId, int $limit): array
    {
        if ($entityType !== HydrationProviderInterface::TYPE_CUSTOMER) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $address = (string) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('customer_entity'), 'email')
                ->where('entity_id = ?', $entityId)
        );
        return $address === '' ? [] : $this->sentEmails->getTo($address, $limit);
    }

    /**
     * @return array<string, int[]> entity type => IDs
     */
    private function getRecords(string $entityType, int $entityId): array
    {
        $records = [$entityType => [$entityId]];
        $tables = $entityType === HydrationProviderInterface::TYPE_CUSTOMER
            // The packages that register these types need the modules with the tables
            ? array_intersect_key(self::OF_CUSTOMER, array_flip($this->lookupPool->getEntityTypes()))
            : [];
        foreach ($tables as $type => [$table, $idField, $connectionName]) {
            $connection = $this->resourceConnection->getConnection($connectionName);
            $records[$type] = $connection->fetchCol(
                $connection->select()
                    ->from($this->resourceConnection->getTableName($table, $connectionName), $idField)
                    ->where('customer_id = ?', $entityId)
                    ->order($idField . ' DESC')
                    ->limit(self::MAX_RECORDS)
            );
        }
        return $records;
    }
}
