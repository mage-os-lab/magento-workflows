<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Engine\LoopRunner;
use MageOS\Workflows\Test\Integration\_files\ProgrammableAction;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * The end-to-end executor spine (docs/08), one scenario per documented walk
 * guarantee, driven over the real DB. A ProgrammableAction is injected under
 * the real `order.add_comment` code via an ActionPool override (no test-scoped
 * di.xml is permitted), so the executor's persist-before-side-effect discipline
 * and its terminal/retryable/skip semantics are observed directly.
 * Branch/switch route by real ConditionEvaluator evaluation; the pinned
 * definition_snapshot is immune to mid-flight edits.
 *
 * @magentoDbIsolation enabled
 */
class ExecutorWalkTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private ProgrammableAction $action;

    protected function setUp(): void
    {
        $this->action = new ProgrammableAction($this->om()->get(ResourceConnection::class));
        array_map($this->seedOrder(...), [1, 123, 124, 125, 999]);
    }

    private function executor(): Executor
    {
        return $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['order.add_comment' => $this->action]),
        ]);
    }

    public function testLinearWalkExecutesStepsInOrderWithRowPersistedBeforeEachSideEffect(): void
    {
        $definition = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => $this->actionStep('success', 's2'),
                's2' => $this->actionStep('success', 's3'),
                's3' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'linear', 'definition' => $definition]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            1,
            1
        );

        $this->executor()->execute((int) $execution->getExecutionId());

        $this->assertSame(['s1', 's2', 's3'], $this->action->ranSteps(), 'Actions run in linear graph order');
        foreach ($this->action->calls as $call) {
            $this->assertSame(
                'running',
                $call['observed_status'],
                'The step row is persisted (status running) BEFORE the side effect runs'
            );
        }
        $this->assertSame('complete', $this->reloadExecution((int) $execution->getExecutionId())->getStatus());
        $this->assertSame(
            ['s1' => 'complete', 's2' => 'complete', 's3' => 'complete'],
            $this->stepStatuses((int) $execution->getExecutionId())
        );
    }

    public function testRootConditionsFalseSkipsWithoutSideEffects(): void
    {
        $definition = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => $this->actionStep('success', null)],
        ];
        $conditions = $this->orderCondition('grand_total', '>=', '500');
        $workflow = $this->createWorkflow([
            'name' => 'root false',
            'definition' => $definition,
            'conditions' => $conditions,
        ]);
        // Trigger snapshot carries grand_total below the threshold: phase-1
        // (no revalidate) evaluates the snapshot => false.
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            999,
            1,
            ['entity_id' => 999, 'grand_total' => 100]
        );

        $this->executor()->execute((int) $execution->getExecutionId());

        $this->assertSame(
            WorkflowExecutionInterface::STATUS_SKIPPED,
            $this->reloadExecution((int) $execution->getExecutionId())->getStatus()
        );
        $this->assertSame([], $this->action->calls, 'No action ran on a skipped execution');
        $this->assertSame([], $this->stepRows((int) $execution->getExecutionId()), 'No step rows on a skip');
    }

    public function testTerminalFailureFailsExecutionAndHaltsLaterSteps(): void
    {
        $definition = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => $this->actionStep('success', 's2'),
                's2' => $this->actionStep('fail_terminal', 's3'),
                's3' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'terminal', 'definition' => $definition]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);

        $this->executor()->execute((int) $execution->getExecutionId());

        $this->assertSame(['s1', 's2'], $this->action->ranSteps(), 's3 is never reached past a terminal failure');
        $statuses = $this->stepStatuses((int) $execution->getExecutionId());
        $this->assertSame('failed', $statuses['s2']);
        $this->assertArrayNotHasKey('s3', $statuses);
        $this->assertSame(
            WorkflowExecutionInterface::STATUS_FAILED,
            $this->reloadExecution((int) $execution->getExecutionId())->getStatus()
        );
    }

    public function testRetryableFailureRethrowsAndParksTheStepPending(): void
    {
        $definition = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => $this->actionStep('fail_retryable', null)],
        ];
        $workflow = $this->createWorkflow(['name' => 'retryable', 'definition' => $definition]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);
        $id = (int) $execution->getExecutionId();

        $threw = false;
        try {
            $this->executor()->execute($id);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'A retryable failure rethrows so the queue redelivers');

        $statuses = $this->stepStatuses($id);
        $this->assertSame('pending', $statuses['s1'], 'The step is parked pending for redelivery');
        // State persisted before the throw: the execution stays running (not terminal).
        $this->assertSame(
            WorkflowExecutionInterface::STATUS_RUNNING,
            $this->reloadExecution($id)->getStatus()
        );
    }

    public function testBranchRoutesByRealConditionEvaluationAgainstTheSnapshot(): void
    {
        $trueTree = $this->orderCondition('grand_total', '>=', '500');
        $definition = [
            'schema' => 1,
            'entry' => 'b1',
            'steps' => [
                'b1' => [
                    'type' => 'branch',
                    'conditions_serialized' => $trueTree,
                    'revalidate_entity' => false,
                    'on_true' => 't1',
                    'on_false' => 'f1',
                ],
                't1' => $this->actionStep('success', null),
                'f1' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'branch', 'definition' => $definition]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            123,
            1,
            ['entity_id' => 123, 'grand_total' => 1000]
        );

        $this->executor()->execute((int) $execution->getExecutionId());

        $this->assertSame(['t1'], $this->action->ranSteps(), 'grand_total 1000 >= 500 routes on_true');
        $this->assertArrayHasKey('b1', $this->stepStatuses((int) $execution->getExecutionId()));
    }

    public function testSwitchRoutesFirstMatchAgainstTheSnapshot(): void
    {
        $usTree = $this->orderCondition('shipping_country', '==', 'US');
        $definition = [
            'schema' => 3,
            'entry' => 'route',
            'steps' => [
                'route' => [
                    'type' => 'switch',
                    'revalidate_entity' => false,
                    'cases' => [
                        ['key' => 'us', 'conditions_serialized' => $usTree, 'next' => 'us_note'],
                    ],
                    'default' => 'row_note',
                ],
                'us_note' => $this->actionStep('success', null),
                'row_note' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'switch', 'definition' => $definition]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            124,
            1,
            ['entity_id' => 124, 'shipping_country' => 'US']
        );

        $this->executor()->execute((int) $execution->getExecutionId());
        $this->assertSame(['us_note'], $this->action->ranSteps(), 'The matched case wins first-match');
    }

    /**
     * revalidate_entity=true re-hydrates the entity fresh from the DB; a
     * condition on the real order's own id proves the walk evaluated the
     * hydrated entity, not the snapshot.
     *
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testBranchRevalidateEntityReHydratesFromDatabase(): void
    {
        $order = $this->seededOrder();
        $orderId = (int) $order->getId();
        $idTree = $this->orderCondition('entity_id', '==', (string) $orderId);
        $definition = [
            'schema' => 1,
            'entry' => 'b1',
            'steps' => [
                'b1' => [
                    'type' => 'branch',
                    'conditions_serialized' => $idTree,
                    'revalidate_entity' => true,
                    'on_true' => 't1',
                    'on_false' => null,
                ],
                't1' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'branch revalidate', 'definition' => $definition]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            $orderId,
            (int) $order->getStoreId(),
            ['entity_id' => $orderId]
        );

        $this->executor()->execute((int) $execution->getExecutionId());
        $this->assertSame(['t1'], $this->action->ranSteps(), 'The re-hydrated order matches its own id');
    }

    public function testLoopStoresOneRowPerItemAndContinuesAfterwards(): void
    {
        $definition = [
            'schema' => 5,
            'entry' => 'l1',
            'steps' => [
                'l1' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'b1', 'next' => 'n1'],
                'b1' => $this->actionStep('success', null),
                'n1' => $this->actionStep('success', null),
            ],
        ];
        $workflow = $this->createWorkflow(['name' => 'loop', 'definition' => $definition]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            125,
            1,
            ['entity_id' => 125, 'items' => [['sku' => 'a'], ['sku' => 'b'], ['sku' => 'c']]]
        );
        $executionId = (int) $execution->getExecutionId();

        $this->executor()->execute($executionId);
        $this->executor()->execute($executionId); // a message delivered twice

        $this->assertSame(['b1', 'b1', 'b1', 'n1'], $this->action->ranSteps());
        $rows = array_map(
            static fn (array $row): array => [$row['step_key'], $row['iteration'], $row['status']],
            $this->stepRows($executionId)
        );
        foreach ([['l1', null], ['b1', 0], ['b1', 1], ['b1', 2], ['n1', null]] as [$key, $iteration]) {
            $this->assertContainsEquals([$key, $iteration, 'complete'], $rows);
        }
        $this->assertCount(5, $rows);
        $this->assertSame(
            WorkflowExecutionInterface::STATUS_COMPLETE,
            $this->reloadExecution($executionId)->getStatus()
        );
    }

    public function testNestedLoopHandsOffInsideTheSecondOrderWithoutRepeatingACompletedLine(): void
    {
        $workflow = $this->createWorkflow(['name' => 'Order lines', 'definition' => [
            'schema' => 5,
            'entry' => 'orders',
            'steps' => [
                'lines' => ['type' => 'foreach', 'list' => 'item.items', 'body' => 'line', 'next' => 'receipt'],
                'orders' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'lines', 'next' => 'done'],
                'line' => $this->actionStep('success', null),
                'receipt' => $this->actionStep('success', null),
                'done' => $this->actionStep('success', null),
            ],
        ]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 125, 1, [
            'entity_id' => 125,
            'items' => [
                ['items' => [['sku' => 'one']]],
                ['items' => [['sku' => 'two'], ['sku' => 'three']]],
            ],
        ]);
        $id = (int) $execution->getExecutionId();
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::exactly(2))->method('publish');
        $worker = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['order.add_comment' => $this->action]),
            'loopRunner' => $this->om()->create(LoopRunner::class, ['secondsPerMessage' => 0, 'publisher' => $publisher]),
        ]);
        $worker->execute($id);
        self::assertSame(['line', 'receipt'], $this->action->ranSteps());
        $worker->execute($id);
        self::assertSame(['line', 'receipt', 'line'], $this->action->ranSteps());
        self::assertSame('orders', $this->reloadExecution($id)->getCurrentStep());
        $this->executor()->execute($id);
        $this->executor()->execute($id);
        self::assertSame(['line', 'receipt', 'line', 'line', 'receipt', 'done'], $this->action->ranSteps());
        $rows = $this->stepRows($id);
        $positions = [];
        foreach ($rows as $row) {
            self::assertSame('complete', $row['status']);
            if ($row['step_key'] === 'line') {
                $positions[] = [(int) $row['parent_iteration'], (int) $row['iteration']];
            }
        }
        self::assertSame([[0, 0], [1, 0], [1, 1]], $positions);
        self::assertCount(9, $rows);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
    }

    /**
     * @magentoConfigFixture mageos_workflows/guards/loop_limit 2
     */
    public function testAnOversizedOuterListCanFailBeforeAnyWorkEvenOnRedelivery(): void
    {
        $workflow = $this->createWorkflow(['name' => 'All orders or stop', 'definition' => [
            'schema' => 5, 'entry' => 'orders', 'steps' => [
                'orders' => [
                    'type' => 'foreach', 'list' => 'trigger.items', 'body' => 'note', 'next' => 'done',
                    'config' => ['stop_on_overflow' => true],
                ],
                'note' => $this->actionStep('success', null),
                'done' => $this->actionStep('success', null),
            ],
        ]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 125, 1, [
            'entity_id' => 125, 'items' => [['sku' => 'one'], ['sku' => 'two'], ['sku' => 'three']],
        ]);
        $id = (int) $execution->getExecutionId();
        $this->executor()->execute($id);
        $this->executor()->execute($id);
        self::assertSame([], $this->action->ranSteps());
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        $rows = $this->stepRows($id);
        self::assertCount(1, $rows);
        self::assertSame('orders', $rows[0]['step_key']);
        self::assertSame('failed', $rows[0]['status']);
        self::assertStringContainsString('limit is 2', (string) $rows[0]['error']);
    }

    /**
     * @magentoConfigFixture mageos_workflows/guards/loop_limit 2
     */
    public function testHandoverDoesNotResetTheSharedLimitOrPartiallyProcessTheSecondList(): void
    {
        $workflow = $this->createWorkflow(['name' => 'Bounded order lines', 'definition' => [
            'schema' => 5,
            'entry' => 'orders',
            'steps' => [
                'orders' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'lines', 'next' => 'done'],
                'lines' => ['type' => 'foreach', 'list' => 'item.items', 'body' => 'line', 'next' => null],
                'line' => $this->actionStep('success', null),
                'done' => $this->actionStep('success', null),
            ],
        ]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 125, 1, [
            'entity_id' => 125,
            'items' => [['items' => [['sku' => 'one']]], ['items' => [['sku' => 'two'], ['sku' => 'three']]]],
        ]);
        $id = (int) $execution->getExecutionId();
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish');
        $worker = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['order.add_comment' => $this->action]),
            'loopRunner' => $this->om()->create(LoopRunner::class, ['secondsPerMessage' => 0, 'publisher' => $publisher]),
        ]);
        $worker->execute($id);
        self::assertSame(['line'], $this->action->ranSteps());
        $this->executor()->execute($id);
        self::assertSame(['line'], $this->action->ranSteps());
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        self::assertStringContainsString('2', (string) $this->stepRows($id)[0]['error']);
    }

    public function testIterationCapHaltsACyclicDefinition(): void
    {
        // Cyclic graph the GraphCheck would reject: stage it past validation.
        $definition = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => $this->actionStep('success', 's2'),
                's2' => $this->actionStep('success', 's1'),
            ],
        ];
        $workflowId = $this->insertWorkflowRow(['name' => 'cyclic', 'definition' => $definition]);
        $execution = $this->seedExecution(
            $workflowId,
            json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            1,
            1
        );

        $this->executor()->execute((int) $execution->getExecutionId());

        $this->assertSame(
            WorkflowExecutionInterface::STATUS_FAILED,
            $this->reloadExecution((int) $execution->getExecutionId())->getStatus(),
            'A cyclic definition trips the hard iteration cap and fails the execution'
        );
        $this->assertGreaterThan(500, count($this->action->calls), 'The walk iterated up to the cap before failing');
    }

    public function testDefinitionSnapshotIsImmuneToMidFlightWorkflowEdits(): void
    {
        $original = [
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => $this->actionStep('success', null)],
        ];
        $workflow = $this->createWorkflow(['name' => 'snapshot immune', 'definition' => $original]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);

        // Mutate the live workflow to an entirely different graph mid-flight.
        $edit = $this->reloadWorkflow((int) $workflow->getWorkflowId());
        $edit->setDefinition(json_encode([
            'schema' => 1,
            'entry' => 'x1',
            'steps' => ['x1' => $this->actionStep('success', null)],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->om()->get(\MageOS\Workflows\Api\WorkflowRepositoryInterface::class)->save($edit);

        $this->executor()->execute((int) $execution->getExecutionId());

        // The pinned snapshot (s1) executed, NOT the live edit (x1).
        $this->assertSame(['s1'], $this->action->ranSteps());
        $this->assertArrayHasKey('s1', $this->stepStatuses((int) $execution->getExecutionId()));
        $this->assertArrayNotHasKey('x1', $this->stepStatuses((int) $execution->getExecutionId()));
    }

    /**
     * @return array an action step mapped to the injected ProgrammableAction
     */
    private function actionStep(string $outcome, ?string $next): array
    {
        return [
            'type' => 'action',
            'action' => 'order.add_comment',
            'config' => ['comment' => 'walk', '__outcome' => $outcome],
            'next' => $next,
        ];
    }
}
