<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\ResourceModel\WorkflowExecution\Grid;

use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\RecordSearch;
use MageOS\WorkflowsAdminUi\Model\Source\RunPeriod;
use Psr\Log\LoggerInterface;

/**
 * Real runs, without the tests from the editor. Finds them by order number, email, SKU and
 * whatever else identifies the record they ran for.
 */
class Collection extends SearchResult
{
    /** Without the stored definition and data, which can be megabytes per page */
    private const COLUMNS = [
        'execution_id', 'uuid', 'workflow_id', 'workflow_version', 'entity_type', 'entity_id', 'store_id', 'status',
        'waiting_for', 'trigger_type', 'current_step', 'origin_uuid', 'retry_of', 'started_by', 'triggered_at', 'completed_at',
    ];

    private const MAX_EMAILED = 1000;

    /**
     * @param string $mainTable
     * @param string|null $resourceModel
     * @param string|null $identifierName
     * @param string|null $connectionName
     */
    public function __construct(
        EntityFactoryInterface $entityFactory,
        LoggerInterface $logger,
        FetchStrategyInterface $fetchStrategy,
        ManagerInterface $eventManager,
        private readonly RecordSearch $recordSearch,
        private readonly RunPeriod $runPeriod,
        private readonly SentEmails $sentEmails,
        private readonly RunAccess $runAccess,
        $mainTable,
        $resourceModel = null,
        $identifierName = null,
        $connectionName = null
    ) {
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    /**
     * @inheritDoc
     *
     * @return $this
     */
    protected function _initSelect()
    {
        $this->getSelect()
            ->from(['main_table' => $this->getMainTable()], self::COLUMNS)
            ->joinLeft(
                ['workflow' => $this->getTable('mageos_workflow')],
                'workflow.workflow_id = main_table.workflow_id',
                [
                    'workflow_name' => new Expression('COALESCE(workflow.name, deleted.name)'),
                    'is_deleted' => new Expression('workflow.workflow_id IS NULL'),
                    'trigger_ref',
                ]
            )
            ->joinLeft(
                ['deleted' => $this->getTable(DeletedWorkflows::TABLE)],
                'deleted.workflow_id = main_table.workflow_id',
                []
            )
            ->where('main_table.mode = ?', WorkflowExecutionInterface::MODE_LIVE);
        foreach (self::COLUMNS as $column) {
            $this->addFilterToMap($column, 'main_table.' . $column);
        }
        $this->addFilterToMap('workflow_name', new Expression('COALESCE(workflow.name, deleted.name)'));

        return $this;
    }

    /**
     * @inheritDoc
     *
     * @param string|string[] $field
     * @param array<int|string, mixed>|int|string|null $condition
     */
    public function addFieldToFilter($field, $condition = null)
    {
        if ($field === 'status') {
            return $this->addStateFilter((array) ($condition['in'] ?? $condition['eq'] ?? []));
        }
        if ($field === 'period') {
            $start = $this->runPeriod->getStart((string) ($condition['eq'] ?? ''));

            return $start === null ? $this : parent::addFieldToFilter('triggered_at', ['gteq' => $start]);
        }
        if ($field === 'origin_uuid') {
            // Always the whole ID, and a search inside of it would read every run
            $condition = ['eq' => trim((string) ($condition['like'] ?? $condition['eq'] ?? ''), '% ')];
        }
        if ($field === 'email_to') {
            $this->getSelect()->where($this->getEmailedSql((string) ($condition['like'] ?? $condition['eq'] ?? '')));

            return $this;
        }
        if ($field === 'triggered_at' && isset($condition['lteq'])) {
            $this->addEndFilter((string) $condition['lteq']);

            return $this;
        }
        if ($field !== 'fulltext') {
            return parent::addFieldToFilter($field, $condition);
        }
        $text = (string) ($condition['like'] ?? '');
        $found = $this->recordSearch->getSql($this->getConnection(), $text, 'main_table');
        $this->getSelect()->where(($found === '' ? '' : $found . ' OR ') . $this->getEmailedSql($text));

        return $this;
    }

    /**
     * Runs that sent an email to an address, of those the user may look into
     *
     * @param string $like as made by ListingDataProvider: escaped and wrapped for LIKE
     */
    private function getEmailedSql(string $like): string
    {
        $ids = $this->sentEmails->findRuns(stripcslashes(trim($like, '%')), self::MAX_EMAILED);
        $ids = array_diff($ids, $this->runAccess->findHidden($ids));

        return $ids === []
            ? '1 = 0'
            : $this->getConnection()->quoteInto('main_table.execution_id IN (?)', $ids, \Zend_Db::INT_TYPE);
    }

    /**
     * The rows are read from the newest run back. Without the ID, all later ones would be read just to skip them.
     */
    private function addEndFilter(string $time): void
    {
        $connection = $this->getConnection();
        $lastId = (int) $connection->fetchOne(
            $connection->select()
                ->from($this->getMainTable(), [new Expression('MAX(execution_id)')])
                ->where('triggered_at <= ?', $time)
        );
        // In one condition, a list connects several with OR
        $this->getSelect()->where('main_table.execution_id <= ' . $lastId . ' AND main_table.triggered_at <= ?', $time);
    }

    /**
     * @param string[] $states see RunState
     * @return $this
     */
    private function addStateFilter(array $states): self
    {
        $connection = $this->getConnection();
        $waitingFor = array_values(array_intersect_key(RunState::WAITING_FOR, array_flip($states)));
        $others = array_values(array_diff(RunState::WAITING_FOR, $waitingFor));
        $isWaiting = in_array(WorkflowExecutionInterface::STATUS_WAITING, $states, true);
        $statuses = array_diff($states, array_keys(RunState::WAITING_FOR));
        $where = [];
        if ($isWaiting && $others !== []) {
            $statuses = array_diff($statuses, [WorkflowExecutionInterface::STATUS_WAITING]);
            $where[] = 'main_table.waiting_for IS NULL';
            $where[] = $connection->quoteInto('main_table.waiting_for NOT IN (?)', $others);
        } elseif (!$isWaiting && $waitingFor !== []) {
            $where[] = $connection->quoteInto('main_table.waiting_for IN (?)', $waitingFor);
        }
        if ($where !== []) {
            $where = ['main_table.status = \'waiting\' AND (' . implode(' OR ', $where) . ')'];
        }
        if ($statuses !== []) {
            $where[] = $connection->quoteInto('main_table.status IN (?)', $statuses);
        }
        $this->getSelect()->where($where === [] ? '1 = 0' : '(' . implode(') OR (', $where) . ')');

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getSelectCountSql()
    {
        $select = parent::getSelectCountSql();
        // The name of the workflow makes no difference for the number
        $select->setPart(Select::FROM, array_slice($select->getPart(Select::FROM), 0, 1, true));
        // The type and the store view have an index for the rows. With that one, MySQL would read every one of these
        // runs to count them, a minute for a million. The index of the list has all it needs, but not at the beginning.
        $select->setPart(Select::WHERE, preg_replace(
            '/`main_table`\.`(entity_type|store_id)`/',
            'CONCAT($0)',
            $select->getPart(Select::WHERE)
        ));

        return $select;
    }

    /**
     * Runs start in the order of their IDs, and those have an index.
     *
     * @inheritDoc
     */
    public function setOrder($field, $direction = self::SORT_ORDER_DESC)
    {
        return parent::setOrder($field === 'triggered_at' ? 'execution_id' : $field, $direction);
    }
}
