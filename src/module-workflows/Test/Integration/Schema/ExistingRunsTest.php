<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Schema;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Setup\Patch\Data\FillExecutionEntityType;
use MageOS\Workflows\Setup\Patch\Data\FillWaitingFor;
use MageOS\Workflows\Setup\Patch\Data\NameEmptyConditions;
use PHPUnit\Framework\TestCase;

/**
 * An upgrade must preserve how old conditions match and where waiting runs continue.
 */
class ExistingRunsTest extends TestCase
{
    private const OLD = '{"type":"A","attribute":"coupon_code","operator":"==","value":""}';
    private const EMPTY = '{"type":"A","attribute":"coupon_code","operator":"empty","value":""}';

    /**
     * @magentoDbIsolation enabled
     */
    public function testUpgradeOfOldRevisionsAndRunsCanBeRepeated(): void
    {
        $manager = Bootstrap::getObjectManager();
        $resource = $manager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $workflow = $resource->getTableName('mageos_workflow');
        $revision = $resource->getTableName('mageos_workflow_revision');
        $execution = $resource->getTableName('mageos_workflow_execution');
        $step = $resource->getTableName('mageos_workflow_execution_step');

        $definition = static fn (string $condition): string => (string) json_encode([
            'schema' => 4,
            'entry' => 'check',
            'steps' => ['check' => ['type' => 'branch', 'conditions_serialized' => $condition]],
        ]);
        $db->insert($workflow, [
            'name' => 'Legacy order',
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'definition' => $definition(self::OLD),
            'conditions_serialized' => self::OLD,
        ]);
        $workflowId = (int) $db->lastInsertId($workflow);
        // More than one page, including a revision which needs no change.
        $revisions = [];
        for ($v = 1; $v <= 101; ++$v) {
            $revisions[] = [
                'workflow_id' => $workflowId,
                'version' => $v,
                'definition' => $definition($v === 2 ? self::EMPTY : self::OLD),
                'conditions_serialized' => self::OLD,
            ];
        }
        $db->insertMultiple($revision, $revisions);

        foreach (['time', 'event', 'retry', 'approval', 'complete', 'existing'] as $index => $kind) {
            $db->insert($execution, [
                'uuid' => sprintf('00000000-0000-0000-0000-%012d', 24000 + $index),
                'workflow_id' => $workflowId,
                'workflow_version' => 1,
                'definition_snapshot' => $definition(self::OLD),
                'entity_id' => $index + 1,
                'entity_type' => $kind === 'existing' ? 'customer' : null,
                'store_id' => 1,
                'status' => $kind === 'complete' ? 'complete' : 'waiting',
                'current_step' => 'check',
                'waiting_for' => $kind === 'existing' ? 'approval' : null,
                'waiting_event' => $kind === 'event' ? 'sales.invoice.created' : null,
            ]);
            $runId = (int) $db->lastInsertId($execution);
            if (in_array($kind, ['retry', 'approval'], true)) {
                $db->insert($step, [
                    'execution_id' => $runId,
                    'step_key' => 'check',
                    'status' => 'waiting',
                    'error' => $kind === 'retry' ? 'Try later' : null,
                ]);
            }
        }

        for ($pass = 1; $pass <= 2; ++$pass) {
            $manager->get(FillExecutionEntityType::class)->apply();
            $manager->get(FillWaitingFor::class)->apply();
            $manager->get(NameEmptyConditions::class)->apply();
            foreach ([$workflow => 1, $revision => 101] as $table => $expected) {
                $count = $db->fetchOne(
                    $db->select()->from($table, 'COUNT(*)')->where('workflow_id = ?', $workflowId)
                        ->where('definition = ?', $definition(self::EMPTY))
                        ->where('conditions_serialized = ?', self::EMPTY)
                );
                $this->assertSame($expected, (int) $count);
            }
            $rows = $db->fetchAll(
                $db->select()->from($execution, ['entity_type', 'waiting_for', 'definition_snapshot'])
                    ->where('workflow_id = ?', $workflowId)->order('execution_id ASC')
            );
            $this->assertSame(
                ['time', 'event', 'retry', 'approval', null, 'approval'],
                array_column($rows, 'waiting_for')
            );
            foreach ($rows as $i => $row) {
                $this->assertSame($i === 5 ? 'customer' : 'sales_order', $row['entity_type']);
                $this->assertSame($definition($i === 4 ? self::OLD : self::EMPTY), $row['definition_snapshot']);
            }
        }
    }
}
