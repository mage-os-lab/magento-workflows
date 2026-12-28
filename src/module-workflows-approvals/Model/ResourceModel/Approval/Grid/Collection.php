<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\ResourceModel\Approval\Grid;

use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\WorkflowsAdminUi\Model\RecordSearch;
use Psr\Log\LoggerInterface;

/**
 * Approvals with the names of their workflow and of who decided. Finds them by their question and by what
 * identifies the record: order number, email, SKU.
 */
class Collection extends SearchResult
{
    private const DECIDER_NAME = 'CONCAT(decider.firstname, \' \', decider.lastname)';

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
        parent::_initSelect();
        $this->getSelect()
            // The list shows another text for the role, but its actions need the role itself
            ->columns(['required_role' => 'main_table.assignee_role'])
            ->joinLeft(
                ['workflow' => $this->getTable('mageos_workflow')],
                'workflow.workflow_id = main_table.workflow_id',
                [
                    'workflow_name' => new Expression('COALESCE(workflow.name, deleted.name)'),
                    'is_deleted' => new Expression('workflow.workflow_id IS NULL'),
                ]
            )
            ->joinLeft(
                ['deleted' => $this->getTable(DeletedWorkflows::TABLE)],
                'deleted.workflow_id = main_table.workflow_id',
                []
            )
            ->joinLeft(
                ['decider' => $this->getTable('admin_user')],
                'main_table.decided_by_type = \'admin\' AND decider.user_id = main_table.decided_by_id',
                ['decided_by' => new Expression(self::DECIDER_NAME)]
            );
        foreach (['workflow_id', 'entity_type', 'status', 'created_at'] as $column) {
            $this->addFilterToMap($column, 'main_table.' . $column);
        }
        $this->addFilterToMap('decided_by', new Expression(self::DECIDER_NAME));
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
        if ($field !== 'fulltext') {
            return parent::addFieldToFilter($field, $condition);
        }
        $like = (string) ($condition['like'] ?? '');
        $found = $this->recordSearch->getSql($this->getConnection(), $like, 'main_table');
        $this->getSelect()->where(
            $this->getConnection()->quoteInto('main_table.title LIKE ?', $like) . ($found === '' ? '' : ' OR ' . $found)
        );
        return $this;
    }
}
