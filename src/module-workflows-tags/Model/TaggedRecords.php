<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Tags\Model\RecordType;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Records with one of their tags, for the test of a workflow
 */
class TaggedRecords extends AbstractTriggerRecords
{
    private const RECORD_TYPES = [
        'order' => 'sales_order',
        'customer' => 'customer',
        'product' => 'catalog_product',
    ];

    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly string $recordType
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName(
                    RecordType::from($this->recordType)->getLinkTable()
                )],
                ['entity_id']
            )
            ->join(
                ['tag' => $this->resourceConnection->getTableName('mageos_tag')],
                'tag.tag_id = main.tag_id',
                ['tag' => 'name']
            )
            ->order(['main.entity_id DESC', 'main.tag_id DESC']);
    }

    public function getRecordType(): string
    {
        return self::RECORD_TYPES[$this->recordType];
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getSearchFields(): array
    {
        return ['tag.name'];
    }

    protected function getHint(array $row): string
    {
        return (string) __('Tag: %1', $row['tag']);
    }

    protected function getPayload(array $row): array
    {
        return ['tag' => (string) $row['tag']];
    }
}
