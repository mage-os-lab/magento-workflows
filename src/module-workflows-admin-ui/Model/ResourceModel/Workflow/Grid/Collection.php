<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\ResourceModel\Workflow\Grid;

use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use MageOS\Workflows\Model\ResourceModel\RunStatistics;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Model\ResourceModel\WorkflowTags;
use Psr\Log\LoggerInterface;

/**
 * Workflows with their tags and the numbers of the last seven days.
 */
class Collection extends SearchResult
{
    /** The same as in WorkflowLifecycle: turning a workflow on or off is no change */
    private const CHANGED_AT = 'COALESCE(draft.updated_at, main_table.applied_at, main_table.updated_at)';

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
        private readonly WorkflowTags $tags,
        private readonly RunStatistics $runStatistics,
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
        $this->getSelect()->from(['main_table' => $this->getMainTable()], [
            'workflow_id', 'name', 'status', 'trigger_type', 'trigger_ref', 'entity_type', 'version',
            'conditions_serialized', 'definition', 'fan_out', 'aggregation',
        ]);
        $this->getSelect()->joinLeft(
            ['draft' => $this->getTable(WorkflowDraft::TABLE)],
            'draft.workflow_id = main_table.workflow_id',
            [
                'has_draft' => new Expression('draft.workflow_id IS NOT NULL'),
                'changed_at' => new Expression(self::CHANGED_AT),
                'changed_by' => new Expression('COALESCE(draft.updated_by, main_table.applied_by)'),
            ]
        );
        $this->addFilterToMap('workflow_id', 'main_table.workflow_id');
        $this->addFilterToMap('changed_at', new Expression(self::CHANGED_AT));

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
        if ($field === 'tags') {
            $this->getSelect()->where(
                sprintf('main_table.workflow_id IN (%s)', $this->selectTagged($condition)),
                null,
                Select::TYPE_CONDITION
            );
            return $this;
        }
        if ($field === 'fulltext') {
            $this->getSelect()->where(sprintf(
                '(%s OR main_table.workflow_id IN (%s))',
                $this->_getConditionSql('main_table.name', $condition),
                $this->selectTagged($condition)
            ), null, Select::TYPE_CONDITION);
            return $this;
        }
        return parent::addFieldToFilter($field, $condition);
    }

    /**
     * @inheritDoc
     */
    protected function _afterLoad()
    {
        parent::_afterLoad();
        $workflowIds = array_map('intval', $this->getColumnValues('workflow_id'));
        $tags = $this->tags->get($workflowIds);
        $statistics = $this->runStatistics->get($workflowIds);
        $websites = $this->getWebsites($workflowIds);
        foreach ($this->_items as $item) {
            $workflowId = (int) $item->getData('workflow_id');
            $item->setData('tags', implode(', ', $tags[$workflowId] ?? []));
            $item->setData('website_ids', $websites[$workflowId] ?? '');
            $item->setData('last_run', $statistics[$workflowId]['last_run'] ?? null);
            $item->setData('runs', $statistics[$workflowId]['runs'] ?? 0);
            $item->setData('errors', $statistics[$workflowId]['errors'] ?? 0);
            $item->setData('retrying', $statistics[$workflowId]['retrying'] ?? 0);
        }
        return $this;
    }

    /**
     * @param int[] $workflowIds
     * @return array<int, string> "1,2" by workflow ID, without those for all websites
     */
    private function getWebsites(array $workflowIds): array
    {
        return $workflowIds === [] ? [] : $this->getConnection()->fetchPairs(
            $this->getConnection()->select()
                ->from(
                    $this->getTable(WorkflowResource::LINK_TABLE),
                    ['workflow_id', new Expression('GROUP_CONCAT(website_id ORDER BY website_id)')]
                )
                ->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE)
                ->group('workflow_id')
        );
    }

    /**
     * @param array<string, mixed>|string $condition
     */
    private function selectTagged($condition): Select
    {
        return $this->getConnection()->select()
            ->from($this->getTable(WorkflowTags::TABLE), 'workflow_id')
            ->where($this->_getConditionSql('tag', $condition), null, Select::TYPE_CONDITION);
    }
}
