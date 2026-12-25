<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Rule\Operators;

/**
 * There was no "is empty", so people compared with nothing: "coupon code is
 * (nothing)". A condition without a value never matches any more. These get
 * the comparison they stood for.
 */
class NameEmptyConditions implements DataPatchInterface
{
    private const PAGE_SIZE = 100;

    private const MEANING = ['==' => Operators::IS_EMPTY, '!=' => Operators::NOT_EMPTY];

    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly ConditionTypeResolver $typeResolver
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply()
    {
        $this->update('mageos_workflow', 'workflow_id', 'definition', 'conditions_serialized');
        $this->update('mageos_workflow_revision', 'revision_id', 'definition', 'conditions_serialized');
        // Runs that go on after a wait have their own copy
        $this->update('mageos_workflow_execution', 'execution_id', 'definition_snapshot', null, ['status IN (?)' => [
            WorkflowExecutionInterface::STATUS_PENDING,
            WorkflowExecutionInterface::STATUS_RUNNING,
            WorkflowExecutionInterface::STATUS_WAITING,
        ]]);
        return $this;
    }

    /**
     * @param array<string, mixed> $where
     */
    private function update(string $table, string $id, string $definition, ?string $conditions, array $where = []): void
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable($table);
        $select = $connection->select()->from($table, array_filter([$id, $definition, $conditions]));
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }
        // A shop may have years of revisions. Keep only one page of definitions in memory.
        $select->order($id . ' ASC')->limit(self::PAGE_SIZE);
        $lastId = 0;
        do {
            $rows = $connection->fetchAll((clone $select)->where($id . ' > ?', $lastId));
            foreach ($rows as $row) {
                $lastId = (int) $row[$id];
                $new = [
                    $definition => $this->typeResolver->mapDefinition((string) $row[$definition], $this->rename(...)),
                ];
                if ($conditions !== null && $row[$conditions] !== null) {
                    $new[$conditions] = $this->rename($row[$conditions]);
                }
                $changes = array_diff_assoc($new, $row);
                if ($changes !== []) {
                    $connection->update($table, $changes, [$id . ' = ?' => $lastId]);
                }
            }
        } while (count($rows) === self::PAGE_SIZE);
    }

    private function rename(string $serialized): string
    {
        $tree = json_decode($serialized, true);
        if (!is_array($tree)) {
            return $serialized;
        }
        $renamed = $this->renameNode($tree);

        return $renamed === $tree
            ? $serialized
            : (string) json_encode($renamed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<int|string, mixed> $node
     * @return array<int|string, mixed>
     */
    private function renameNode(array $node): array
    {
        if (Operators::isUnfinished($node)) {
            $node['operator'] = self::MEANING[$node['operator'] ?? ''] ?? $node['operator'] ?? '';
        }
        foreach ((array) ($node['conditions'] ?? []) as $index => $child) {
            $node['conditions'][$index] = is_array($child) ? $this->renameNode($child) : $child;
        }
        return $node;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies()
    {
        return [UpdateRenamedConditionTypes::class];
    }

    /**
     * @inheritDoc
     */
    public function getAliases()
    {
        return [];
    }
}
