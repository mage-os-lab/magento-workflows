<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Tags\Model\RecordType;
use MageOS\Workflows\Model\Rule\NameList;
use MageOS\WorkflowsScheduler\Model\RecordIdFilterInterface;

/**
 * Lets a schedule start with the records that have the tags of its condition
 */
class ScheduleTagFilter implements RecordIdFilterInterface
{
    private readonly RecordType $type;

    public function __construct(
        private readonly TagSearch $tagSearch,
        private readonly ResourceConnection $resourceConnection,
        string $recordType
    ) {
        $this->type = RecordType::from($recordType);
    }

    /**
     * @inheritDoc
     */
    public function getRecordIds(string $operator, mixed $value): ?Expression
    {
        $names = NameList::parse($value);
        // Most records don't have a certain tag, so looking for those is no shortcut
        if ($names === [] || !in_array($operator, [NameList::ANY, NameList::ALL], true)) {
            return null;
        }
        $connection = $this->resourceConnection->getConnection();
        $table = fn (string $name): string => $this->resourceConnection->getTableName($name);

        return new Expression(
            'SELECT entity_id FROM ' . $table($this->type->getLinkTable()) . ' WHERE ' . $this->tagSearch->getCondition(
                $this->type,
                'entity_id',
                $operator,
                $names,
                static fn (string $name): string => (string) $connection->quote($name),
                $table
            )
        );
    }
}
