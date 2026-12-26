<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;

/**
 * Looks up records for "Get data" steps. All filters, the sort order and the
 * maximum run in the database.
 */
class RecordSearch
{
    public const MAX_RECORDS = 1000;
    public const DEFAULT_RECORDS = 10;

    /** Counting stops here. Nobody needs the exact number behind "more than 10,000". */
    public const MAX_COUNT = 10000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ConditionSql $conditionSql,
        private readonly AuthorizationInterface $authorization,
        private readonly RoleLocatorInterface $roleLocator
    ) {
    }

    /**
     * Whether the current user may see such records. Without this check a test
     * run would show customers to somebody who can't open them in the admin.
     * Runs in the background have no user and were checked when saving.
     */
    public function isAllowed(RecordSource $source): bool
    {
        return !$this->roleLocator->getAclRoleId() || $this->authorization->isAllowed($source->getAclResource());
    }

    /**
     * @param string $conditions serialized condition tree
     * @param string $sort code of a field, or nothing for the newest first
     * @param int[] $websiteIds only records of these websites; none means all
     * @return array<int, array<string, mixed>>
     * @throws SearchException
     */
    public function find(
        RecordSource $source,
        string $conditions,
        string $sort = '',
        bool $isDescending = true,
        int $limit = self::DEFAULT_RECORDS,
        array $websiteIds = []
    ): array {
        $sortField = $this->getSortField($source, $sort);
        $select = $this->selectRecords(
            $source,
            $conditions,
            $websiteIds,
            $sortField !== null ? [$sortField] : []
        );
        $direction = $isDescending ? ' DESC' : ' ASC';
        if ($sortField !== null) {
            $select->order(new \Zend_Db_Expr($sortField->column . $direction));
        }
        $select->order(new \Zend_Db_Expr('main.' . $source->getIdColumn() . $direction));
        $select->limit(max(1, min($limit, self::MAX_RECORDS)));

        return array_values($this->fetch($source, $select));
    }

    /**
     * The same records again, as they are now. Those that are gone are missing.
     *
     * @param array<int, int|string> $ids
     * @return array<int, array<string, mixed>> by ID
     */
    public function reload(RecordSource $source, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $select = $this->selectRecords($source, '');
        $select->where('main.' . $source->getIdColumn() . ' IN (?)', array_map('intval', $ids));

        return $this->fetch($source, $select);
    }

    /**
     * @param int[] $websiteIds
     * @param Field[] $used
     * @throws SearchException
     */
    private function selectRecords(
        RecordSource $source,
        string $conditions,
        array $websiteIds = [],
        array $used = []
    ): Select {
        $fields = array_filter(
            $source->getFields(),
            static fn (Field $field): bool => $field->isInResult && !$field->isAddedLater
        );
        $columns = ['entity_id' => 'main.' . $source->getIdColumn()];
        foreach ($fields as $code => $field) {
            $columns[$code] = $field->column;
        }
        return $this->createSelect($source, $conditions, $websiteIds, [...array_values($fields), ...$used])
            ->columns(array_map(static fn (string $column) => new \Zend_Db_Expr($column), $columns));
    }

    /**
     * @return array<int, array<string, mixed>> by ID
     */
    private function fetch(RecordSource $source, Select $select): array
    {
        $records = [];
        foreach ($this->getConnection($source)->fetchAll($select) as $row) {
            $records[$row['entity_id']] = [LoopItems::RECORD_TYPE => $source->getRecordType()] + $row;
        }
        return $source->complete($records);
    }

    /**
     * @param int[] $websiteIds
     * @param bool $isExact false stops at MAX_COUNT + 1
     * @throws SearchException
     */
    public function count(
        RecordSource $source,
        string $conditions,
        array $websiteIds = [],
        bool $isExact = false
    ): int {
        $connection = $this->getConnection($source);
        $select = $this->createSelect($source, $conditions, $websiteIds)
            ->columns(['id' => new \Zend_Db_Expr('main.' . $source->getIdColumn())]);
        if (!$isExact) {
            $select->limit(self::MAX_COUNT + 1);
        }
        return (int) $connection->fetchOne(
            $connection->select()->from(['matches' => $select], [new \Zend_Db_Expr('COUNT(*)')])
        );
    }

    /**
     * What is wrong with a search before it runs, or null
     */
    public function getProblem(RecordSource $source, string $conditions, string $sort = ''): ?string
    {
        try {
            $this->conditionSql->build(
                $this->decode($conditions),
                $source->getFields(),
                static fn (string $value): string => "''",
                static fn (string $table): string => $table,
                true
            );
            $this->getSortField($source, $sort);
        } catch (SearchException $e) {
            return $e->getMessage();
        }
        return null;
    }

    /**
     * The matching records without columns, for sums and the like
     *
     * @param int[] $websiteIds
     * @param Field[] $used fields whose tables are needed besides those of the conditions
     * @throws SearchException
     */
    public function createSelect(
        RecordSource $source,
        string $conditions,
        array $websiteIds = [],
        array $used = []
    ): Select {
        $connection = $this->getConnection($source);
        $fields = array_map(static fn (Field $field): Field => $field->forSearch(), $source->getFields());
        $where = [];
        foreach ([$this->decode($conditions), $this->getScopeConditions($source, $websiteIds)] as $tree) {
            if (empty($tree['conditions'])) {
                continue;
            }
            $where[] = $this->conditionSql->build(
                $tree,
                $fields,
                static fn (string $value): string => (string) $connection->quote($value),
                fn (string $table): string => $connection->quoteIdentifier(
                    $this->resourceConnection->getTableName($table, $source->getConnectionName())
                ),
                false,
                $websiteIds
            );
            array_push($used, ...array_values(
                array_intersect_key($fields, array_flip($this->conditionSql->getUsedFields($tree)))
            ));
        }
        if ($source->getFilter() !== null) {
            $where[] = $source->getFilter();
        }

        $select = $connection->select()->from(
            ['main' => $this->resourceConnection->getTableName($source->getTable(), $source->getConnectionName())],
            []
        );
        foreach ($this->getNeededJoins($source, $used, (string) $source->getFilter()) as $alias => [$table, $condition]) {
            $select->joinLeft(
                [$alias => $table instanceof Select
                    ? $table
                    : $this->resourceConnection->getTableName($table, $source->getConnectionName())],
                $condition,
                []
            );
        }
        foreach ($where as $sql) {
            // The type keeps Zend from replacing question marks in the values
            $select->where($sql, null, Select::TYPE_CONDITION);
        }
        return $select;
    }

    /**
     * @param Field[] $used
     * @return array<string, array{0: string|Select, 1: string}>
     */
    private function getNeededJoins(RecordSource $source, array $used, string $sql): array
    {
        foreach ($used as $field) {
            $sql .= ' ' . $field->column . ' ' . ($field->related['of'] ?? '');
        }
        $needed = [];
        // From the last one, because a join can build on an earlier one
        foreach (array_reverse($source->getJoins(), true) as $alias => $join) {
            if (preg_match('/\b' . $alias . '\./', $sql)) {
                $needed[$alias] = $join;
                $sql .= ' ' . $join[1];
            }
        }
        return array_reverse($needed, true);
    }

    /**
     * The websites a workflow is limited to
     *
     * @return int[]
     */
    public function websitesFor(ExecutionContextInterface $context): array
    {
        if ($context instanceof ExecutionContext && $context->getPreviewWebsites() !== null) {
            return $context->getPreviewWebsites();
        }
        return $this->getWorkflowWebsites((int) $context->getExecution()->getWorkflowId());
    }

    /**
     * @return int[]
     */
    public function getWorkflowWebsites(int $workflowId): array
    {
        if ($workflowId <= 0) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(WorkflowResource::LINK_TABLE), 'website_id')
                ->where('workflow_id = ?', $workflowId)
        ));
    }

    /**
     * The time zone in which a search with these websites understands days
     *
     * @param int[] $websiteIds
     */
    public function getTimezone(array $websiteIds): \DateTimeZone
    {
        return $this->conditionSql->getTimezone($websiteIds);
    }

    /**
     * @param int[] $websiteIds
     * @return array<string, mixed>
     */
    private function getScopeConditions(RecordSource $source, array $websiteIds): array
    {
        $scope = $source->getScopeFields();
        if ($websiteIds === [] || $scope === []) {
            return [];
        }
        if (isset($scope['website'])) {
            [$field, $ids] = [$scope['website'], $websiteIds];
        } else {
            $connection = $this->resourceConnection->getConnection();
            $field = $scope['store'];
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('store'), 'store_id')
                    ->where('website_id IN (?)', $websiteIds)
            );
        }
        if (!empty($scope['all'])) {
            $ids[] = 0;
        }
        return ['conditions' => [['attribute' => $field, 'operator' => '()', 'value' => $ids]]];
    }

    private function getSortField(RecordSource $source, string $sort): ?Field
    {
        if ($sort === '') {
            return null;
        }
        $field = $source->getFields()[$sort] ?? null;
        if ($field === null || !$field->isSortable()) {
            throw new SearchException(
                (string) __('You can\'t sort by "%1". Choose another field.', $field->label ?? $sort)
            );
        }
        return $field->forSearch();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $conditions): array
    {
        if (trim($conditions) === '') {
            return [];
        }
        $tree = json_decode($conditions, true);
        if (!is_array($tree)) {
            throw new SearchException((string) __('The conditions are broken. Remove them and add them again.'));
        }
        return $tree === [] || isset($tree['conditions']) ? $tree : ['conditions' => [$tree]];
    }

    private function getConnection(RecordSource $source): AdapterInterface
    {
        return $this->resourceConnection->getConnection($source->getConnectionName());
    }
}
