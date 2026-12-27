<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Cron\FlushBatches;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Many events, one run, with the classes as di.xml puts them together
 *
 * @magentoDbIsolation enabled
 */
class BatchTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testEventsAreCollectedUntilTheWindowCloses(): void
    {
        $workflowId = (int) $this->createWorkflow(['definition' => $this->notice()])->getWorkflowId();
        $this->db()->update(
            $this->table('mageos_workflow'),
            ['aggregation' => '{"mode":"window","window":{"type":"interval","duration":"PT1H"}}'],
            ['workflow_id = ?' => $workflowId]
        );
        $dispatcher = $this->om()->create(DispatcherInterface::class);

        $dispatcher->dispatch($workflowId, ['entity_id' => 501, 'store_id' => 1]);
        $dispatcher->dispatch($workflowId, ['entity_id' => 502, 'store_id' => 1]);
        $this->assertSame([], $this->runs($workflowId));

        $this->rewindTimestamp('mageos_workflow_batch', 'flush_due_at', $this->gmPast(60), 'workflow_id', $workflowId);
        $this->om()->create(FlushBatches::class)->execute();

        $runs = $this->runs($workflowId);
        $this->assertCount(1, $runs);
        $trigger = json_decode($runs[0]['context'], true)['trigger'];
        $this->assertSame(2, $trigger['count']);
        $this->assertEquals([501, 502], array_column($trigger['items'], 'entity_id'));
    }

    public function testTwoWorkflowsOnTheSameScheduleSendSeparateDigests(): void
    {
        // Keep the daily boundary away from the test, even when it runs around midnight.
        $cron = gmdate('i G', time() + 7200) . ' * * *';
        $options = [
            'definition' => $this->notice(),
            'aggregation' => [
                'mode' => 'window',
                'window' => ['type' => 'schedule', 'cron' => $cron, 'timezone' => 'UTC'],
            ],
        ];
        $first = (int) $this->createWorkflow($options)->getWorkflowId();
        $second = (int) $this->createWorkflow($options)->getWorkflowId();
        $dispatcher = $this->om()->create(DispatcherInterface::class);
        $dispatcher->dispatch($first, ['entity_id' => 501, 'store_id' => 1]);
        $dispatcher->dispatch($second, ['entity_id' => 502, 'store_id' => 1]);
        $dispatcher->dispatch($first, ['entity_id' => 503, 'store_id' => 1]);

        foreach ([$first, $second] as $id) {
            $this->assertSame([], $this->runs($id));
            $this->rewindTimestamp('mageos_workflow_batch', 'flush_due_at', $this->gmPast(60), 'workflow_id', $id);
        }
        $this->om()->create(FlushBatches::class)->execute();

        foreach ([$first => [501, 503], $second => [502]] as $id => $expected) {
            $runs = $this->runs($id);
            $this->assertCount(1, $runs);
            $trigger = json_decode($runs[0]['context'], true, 512, JSON_THROW_ON_ERROR)['trigger'];
            $this->assertEquals($expected, array_column($trigger['items'], 'entity_id'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function notice(): array
    {
        return [
            'schema' => 4,
            'entry' => 's1',
            'steps' => ['s1' => [
                'type' => 'action',
                'action' => 'notify.admin',
                'config' => ['title' => '{{ trigger.count }} orders'],
                'next' => null,
            ]],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runs(int $workflowId): array
    {
        $select = $this->db()->select()
            ->from($this->table('mageos_workflow_execution'))
            ->where('workflow_id = ?', $workflowId);

        return $this->db()->fetchAll($select);
    }
}
