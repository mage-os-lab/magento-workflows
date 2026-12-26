<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Returns for the test of a workflow. It runs for the order.
 */
class ReturnRecords extends AbstractTriggerRecords
{
    /**
     * @param ResourceConnection $resourceConnection
     * @param TimezoneInterface $timezone
     * @param EntityLookupPool $lookupPool
     * @param ReturnPayload $returnPayload
     * @param string $status only returns with this status
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly ReturnPayload $returnPayload,
        private readonly string $status = ''
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        $select = $this->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('rma_entity')],
                ['entity_id', 'order_id', 'increment_id']
            )
            ->joinLeft(
                ['status' => $this->resourceConnection->getTableName('rma_status')],
                'status.entity_id = main.status_id',
                ['status' => 'label']
            )
            ->order('main.entity_id DESC');

        return $this->status !== '' ? $select->where('status.code = ?', $this->status) : $select;
    }

    public function getRecordType(): string
    {
        return 'sales_order';
    }

    protected function getRecordField(): string
    {
        return 'order_id';
    }

    protected function getSearchFields(): array
    {
        return ['main.increment_id'];
    }

    protected function getHint(array $row): string
    {
        return (string) __('Return #%1, %2', $row['increment_id'], $row['status']);
    }

    protected function getPayload(array $row): array
    {
        return ['return' => $this->returnPayload->build((int) $row['entity_id'])];
    }
}
