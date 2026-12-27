<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Test\Integration\_files\TimedDispatcher;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the real unique key, transaction and cutoff for each workflow and record.
 *
 * @magentoDbIsolation enabled
 */
class DispatcherDebounceTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private TimedDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->dispatcher = $this->om()->create(TimedDispatcher::class);
    }

    public function testFirstDispatchPassesSecondWithinWindowIsDebounced(): void
    {
        $id = $this->enabledWorkflowId();

        $first = $this->dispatcher->dispatch($id, ['entity_id' => 700, 'store_id' => 1]);
        $this->dispatcher->timestamp++;
        $second = $this->dispatcher->dispatch($id, ['entity_id' => 700, 'store_id' => 1]);

        $this->assertNotNull($first, 'The first dispatch in the window passes');
        $this->assertTrue($second === null, 'Ignore a repeat one second later, even after the minute changes');
        $this->assertSame(1, $this->executionCount($id), 'Exactly one execution was created');
    }

    public function testDebounceIsKeyedPerWorkflowAndEntity(): void
    {
        $id = $this->enabledWorkflowId();
        $other = $this->enabledWorkflowId();

        $this->assertNotNull($this->dispatcher->dispatch($id, ['entity_id' => 710, 'store_id' => 1]));
        // Same workflow, different entity: not debounced.
        $this->assertNotNull($this->dispatcher->dispatch($id, ['entity_id' => 711, 'store_id' => 1]));
        // Different workflow, same entity: not debounced.
        $this->assertNotNull($this->dispatcher->dispatch($other, ['entity_id' => 710, 'store_id' => 1]));
    }

    public function testOnlyAcceptedChangesStartAWindowAndAChain(): void
    {
        $id = $this->enabledWorkflowId();
        $payload = ['entity_id' => 720, 'store_id' => 1];
        $first = $this->dispatcher->dispatch($id, $payload);
        $this->assertNotNull($first);
        $this->dispatcher->timestamp += 59;
        $this->assertTrue($this->dispatcher->dispatch($id, $payload) === null);
        $this->dispatcher->timestamp++;
        $next = $this->dispatcher->dispatch($id, $payload);
        $this->assertNotNull($next, 'Ignoring a duplicate must not extend the window');
        $this->assertNotSame(
            json_decode((string) $first->getContext(), true)['workflow']['root'],
            json_decode((string) $next->getContext(), true)['workflow']['root']
        );
        $this->assertSame(2, $this->executionCount($id));
    }

    public function testChangedDataAndSeparateEventsPassButRedeliveryKeepsItsIdentity(): void
    {
        $id = $this->enabledWorkflowId();
        $payload = ['entity_id' => 730, 'store_id' => 1];
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload + ['status' => 'pending']));
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload + ['status' => 'processing']));
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload + ['event_id' => 'a']));
        $this->dispatcher->timestamp += 120;
        $this->assertTrue($this->dispatcher->dispatch($id, $payload + ['event_id' => 'a']) === null);
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload + ['event_id' => 'b']));
        $this->assertSame(4, $this->executionCount($id));
    }

    /**
     * @magentoConfigFixture mageos_workflows/guards/debounce_window_seconds 5
     */
    public function testRelatedRecordsUseTheConfiguredWindowAcrossDeliveries(): void
    {
        $id = $this->enabledWorkflowId();
        $payload = ['entity_id' => 740, 'store_id' => 1, 'origin' => ['entity_id' => 741]];
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload));
        $this->dispatcher->timestamp += 4;
        $payload['origin']['trace_uuid'] = 'another-delivery';
        $this->assertTrue($this->dispatcher->dispatch($id, $payload) === null);
        $this->dispatcher->timestamp++;
        $this->assertNotNull($this->dispatcher->dispatch($id, $payload));
        $this->assertSame(2, $this->executionCount($id));
    }

    public function testDebounceTableHasUniqueKeyOnWorkflowEntityBucket(): void
    {
        $connection = $this->db();
        $indexes = $connection->getIndexList($this->table('mageos_workflow_debounce'));

        $found = false;
        foreach ($indexes as $index) {
            $columns = array_map('strtolower', $index['COLUMNS_LIST'] ?? []);
            $type = strtolower((string) ($index['INDEX_TYPE'] ?? $index['TYPE'] ?? ''));
            if ($type === 'unique' && $columns === ['workflow_id', 'entity_id', 'time_bucket']) {
                $found = true;
                break;
            }
        }
        $this->assertTrue(
            $found,
            'The atomic debounce relies on a UNIQUE key over (workflow_id, entity_id, time_bucket)'
        );
    }

    /**
     * The config path the dispatcher reads for the window is the one exercised
     * by this suite's config fixture annotations.
     */
    public function testDebounceWindowConfigPathIsStable(): void
    {
        $this->assertSame('mageos_workflows/guards/debounce_window_seconds', Dispatcher::CONFIG_DEBOUNCE_WINDOW);
    }

    private function enabledWorkflowId(): int
    {
        return (int) $this->createWorkflow([
            'name' => 'debounce ' . uniqid('', true),
            'status' => WorkflowInterface::STATUS_ENABLED,
            'definition' => [
                'schema' => 1,
                'entry' => 's1',
                'steps' => [
                    's1' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'd'], 'next' => null],
                ],
            ],
        ])->getWorkflowId();
    }

    private function executionCount(int $workflowId): int
    {
        $connection = $this->db();
        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->table('mageos_workflow_execution'), 'COUNT(*)')
                ->where('workflow_id = ?', $workflowId)
        );
    }
}
