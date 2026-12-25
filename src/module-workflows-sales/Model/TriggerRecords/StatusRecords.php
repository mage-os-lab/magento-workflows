<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Orders with their last change of status
 */
class StatusRecords extends AbstractOrderRecords
{
    /** @var array<string, string>|null */
    private ?array $labels = null;

    /**
     * @param ResourceConnection $resourceConnection
     * @param TimezoneInterface $timezone
     * @param EntityLookupPool $lookupPool
     * @param string $field only orders with this "state" or "status", empty for all whose status changed
     * @param string $value
     * @param string[] $payloadFields what the event adds: from_status, to_status
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly string $field = '',
        private readonly string $value = '',
        private readonly array $payloadFields = []
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        $previous = $this->getConnection()->select()
            ->from(
                ['history' => $this->resourceConnection->getTableName('sales_order_status_history', 'sales')],
                ['status']
            )
            ->where('history.parent_id = main.entity_id')
            ->where('history.status <> main.status')
            ->order('history.entity_id DESC')
            ->limit(1);
        $select = $this->select('sales_order', [
            'entity_id', 'to_status' => 'status', 'from_status' => new \Zend_Db_Expr('(' . $previous . ')'),
        ]);

        return $this->field !== ''
            ? $select->where('main.' . $this->field . ' = ?', $this->value)
            : $select->having('from_status IS NOT NULL');
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getHint(array $row): string
    {
        $status = $this->getLabel((string) $row['to_status']);

        return $row['from_status']
            ? (string) __('%1, before: %2', $status, $this->getLabel($row['from_status']))
            : $status;
    }

    protected function getPayload(array $row): array
    {
        return array_map('strval', $this->pick($row, $this->payloadFields));
    }

    private function getLabel(string $status): string
    {
        $connection = $this->getConnection();
        $this->labels ??= $connection->fetchPairs($connection->select()->from(
            $this->resourceConnection->getTableName('sales_order_status', 'sales'),
            ['status', 'label']
        ));

        return (string) ($this->labels[$status] ?? $status);
    }
}
