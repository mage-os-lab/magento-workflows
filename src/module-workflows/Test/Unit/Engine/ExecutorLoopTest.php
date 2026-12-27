<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Engine;

use MageOS\Workflows\Model\Engine\StepRows;
use MageOS\Workflows\Test\Unit\Stub\ExecutorFactory;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\EndsRunInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\Queue\RunLock;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Test\Unit\Stub\InMemoryStepTable;
use MageOS\Workflows\Test\Unit\Stub\RecordingCircuitBreaker;
use MageOS\Workflows\Test\Unit\Stub\RecordingRunHistory;
use MageOS\Workflows\Test\Unit\Stub\StubConditionEvaluator;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "For each": order of the steps, what a step sees, failing items, limits and
 * carrying on after a crash.
 */
class ExecutorLoopTest extends TestCase
{
    private InMemoryStepTable $steps;
    private WorkflowExecutionStub $execution;
    private RecordingCircuitBreaker $circuitBreaker;

    /** @var string[] what the actions saw, in order */
    public array $log = [];

    /** @var array<string, string[]> */
    private array $events = [];

    public function setUp(): void
    {
        $this->steps = new InMemoryStepTable();
        $this->circuitBreaker = new RecordingCircuitBreaker();
        $this->log = [];
    }

    public function testEveryItemRunsTheBodyAndThenTheRunContinues(): void
    {
        $this->runLoop($this->definition(), ['A', 'B', 'C']);

        $this->assertSame(
            ['note:1 A', 'mail:1 A noted', 'note:2 B', 'mail:2 B noted', 'note:3 C', 'mail:3 C noted', 'after:3 of 3'],
            $this->log
        );
        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
        $this->assertSame('complete', $this->steps->row('mail', 2)['status']);
        $this->assertSame('complete', $this->steps->row('loop')['status']);
        $context = json_decode((string) $this->execution->getContext(), true);
        $this->assertSame(3, $context['steps']['loop']['count']);
        // Results of a single item mean nothing after the loop
        $this->assertFalse(isset($context['steps']['note']));
    }

    /**
     * Texts are filled in once. A second time would give a customer whose name
     * is {{ secrets.api_key }} the key.
     */
    public function testWhatACustomerTypesIsNeverATemplate(): void
    {
        $definition = $this->definition();
        $definition['steps']['note']['config']['line'] = '{{ item }}';
        $definition['steps']['after']['config']['line'] = 'Hello {{ trigger.items | first }}';
        $this->runLoop($definition, ['{{ workflow.entity_type }}']);
        $this->assertSame('{{ workflow.entity_type }}', $this->log[0]);
        $this->assertSame('Hello {{ workflow.entity_type }}', end($this->log));
    }

    public function testEmptyAndMissingListsRunNothingAndContinue(): void
    {
        foreach ([[], null, 'text', ['sku' => 'a record, not a list']] as $list) {
            $this->setUp();
            $this->runLoop($this->definition(), $list);
            $this->assertSame(['after:0 of 0'], $this->log);
            $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
        }
    }

    public function testFailingItemIsReportedAndTheOthersStillRun(): void
    {
        $this->runLoop($this->definition(), ['A', 'fail', 'C'], ['mail' => static function (string $line): ActionResult {
            return str_contains($line, 'fail') ? ActionResult::failure('No address') : ActionResult::success();
        }]);

        $this->assertSame('after:3 of 3', end($this->log));
        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
        $this->assertSame('failed', $this->steps->row('mail', 1)['status']);
        $output = json_decode($this->steps->row('loop')['result'], true)['output'];
        $this->assertSame(2, $output['succeeded']);
        $this->assertSame(1, $output['failed']);
        $this->assertSame([['item' => 2, 'step' => 'mail', 'error' => 'No address']], $output['errors']);
        $this->assertSame(
            ['1 of 3 items failed. The first one: No address'],
            $this->events['workflow_execution_items_failed']
        );
    }

    public function testARunWhereNoItemWorkedCountsAsFailed(): void
    {
        $isGood = static fn (string $line): bool => str_contains($line, 'good');
        $mail = ['mail' => static fn (string $line): ActionResult => $isGood($line)
            ? ActionResult::success()
            : ActionResult::failure('No address')];
        $this->runLoop($this->definition(), ['A', 'B'], $mail);
        $this->assertSame(['mail: 2 of 2 items failed. The first one: No address'], $this->circuitBreaker->runs);

        $this->setUp();
        $this->runLoop($this->definition(), ['A', 'good'], $mail);
        $this->assertSame(['ok'], $this->circuitBreaker->runs);
    }

    public function testCrashContinuesAtTheStepAndNeverRepeatsFinishedOnes(): void
    {
        // The process dies after the mail went out, before its row says so
        $this->steps = new class extends InMemoryStepTable {
            public bool $die = true;

            public function update($table, array $bind, $where = ''): int
            {
                $row = $this->rows[$where['step_execution_id = ?'] ?? 0] ?? [];
                if ($this->die && ($row['step_key'] ?? '') === 'mail' && ($row['iteration'] ?? 0) === 1) {
                    throw new \RuntimeException('connection lost');
                }
                return parent::update($table, $bind, $where);
            }
        };
        try {
            $this->runLoop($this->definition(), ['A', 'B', 'C']);
            $this->fail('The run must be interrupted');
        } catch (\RuntimeException $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }
        $this->assertSame(WorkflowExecutionInterface::STATUS_RUNNING, $this->execution->getStatus());

        $this->steps->die = false;
        $before = count($this->log);
        $this->executor()->execute(101);

        // Item 2: "note" is done and keeps its result, only "mail" has to run again, with the same key
        $this->assertSame(
            ['mail:2 B noted', 'note:3 C', 'mail:3 C noted', 'after:3 of 3'],
            array_slice($this->log, $before)
        );
        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
    }

    public function testATemporaryErrorDoesNotSkipTheStepItHappenedIn(): void
    {
        $this->steps = new class extends InMemoryStepTable {
            public bool $die = true;

            public function update($table, array $bind, $where = ''): int
            {
                $row = $this->rows[$where['step_execution_id = ?'] ?? 0] ?? [];
                if ($this->die && ($row['step_key'] ?? '') === 'mail' && ($row['iteration'] ?? 0) === 1) {
                    throw new \RuntimeException('connection lost');
                }
                return parent::update($table, $bind, $where);
            }
        };
        $this->newRun($this->definition(), ['A', 'B', 'C']);
        $retryLater = new RetryLater(
            $this->steps,
            $this->executor(),
            new SecretMask(),
            new RecordingRunHistory(),
            $this->executionRepository(),
            $this->eventManager(),
            new NullLogger()
        );
        $lock = new RunLock(new StubLockManager(), new NullLogger());
        $cache = new EntityCacheCleaner();
        (new ExecuteConsumer($this->executor(), new NullLogger(), $cache, $retryLater, $lock))->process('101');

        $this->assertSame('waiting', $this->steps->row('loop')['status']);
        $this->assertSame('connection lost', $this->steps->row('loop')['error']);
        $this->assertSame('running', $this->steps->row('mail', 1)['status']);

        $this->steps->die = false;
        $before = count($this->log);
        // What ResumeSweeper does after the wait
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_PENDING);
        $repository = $this->executionRepository();
        (new ResumeConsumer($repository, $this->executor(), $this->steps, new NullLogger(), $cache, $retryLater, $lock))
            ->process('101');

        $this->assertSame(
            ['mail:2 B noted', 'note:3 C', 'mail:3 C noted', 'after:3 of 3'],
            array_slice($this->log, $before)
        );
        $this->assertSame('complete', $this->steps->row('loop')['status']);
        $this->assertNull($this->steps->row('loop')['error']);
    }

    /** @return array<string, mixed> */
    private function nested(): array
    {
        $graph = $this->definition();
        $graph['steps']['loop']['body'] = 'items';
        $graph['steps']['items'] = ['type' => 'foreach', 'list' => 'item.lines', 'body' => 'note', 'next' => 'mail'];
        $graph['steps']['note']['next'] = null;
        $graph['steps']['note']['config']['line'] = '{{ loop.parent_index }}.{{ loop.index }} '
            . '{{ loop.parent.number }} {{ item.sku }}';
        $graph['steps']['mail']['config']['line'] = '{{ item.number }}: {{ steps.items.count }}';
        return $graph;
    }

    public function testEachParentGetsItsOwnItemsAndSummaryEvenForAnEmptyList(): void
    {
        $this->runLoop($this->nested(), [
            ['number' => 'A', 'lines' => [['sku' => 'hat'], ['sku' => 'bag']]],
            ['number' => 'B', 'lines' => []],
            ['number' => 'C', 'lines' => [['sku' => 'cup']]],
        ]);
        self::assertSame(['1.1 A hat', '1.2 A bag', 'A: 2', 'B: 0', '3.1 C cup', 'C: 1', 'after:3 of 3'], $this->log);
        self::assertSame('complete', $this->steps->row('note', 0, 0)['status']);
        self::assertNull($this->steps->row('note', 0, 1));
        self::assertSame('complete', $this->steps->row('note', 0, 2)['status']);
        $context = json_decode((string) $this->execution->getContext(), true);
        self::assertSame(['loop', 'after'], array_keys($context['steps']));
    }

    public function testTwoFailuresOnTheSameOrderCountAsOneFailedOrder(): void
    {
        $this->runLoop($this->nested(), [
            ['number' => 'A', 'lines' => [['sku' => 'hat'], ['sku' => 'bag']]],
            ['number' => 'B', 'lines' => [['sku' => 'cup']]],
        ], ['note' => static fn (string $line) => str_contains($line, ' A ')
            ? ActionResult::failure('Check stock')
            : ActionResult::success()]);
        $summary = json_decode($this->steps->row('loop')['result'], true)['output'];
        self::assertSame(1, $summary['failed']);
        self::assertSame(1, $summary['succeeded']);
        self::assertSame(2, json_decode($this->steps->row('items', 0)['result'], true)['output']['failed']);
        self::assertSame('complete', $this->steps->row('note', 0, 1)['status']);
        self::assertCount(1, $this->events['workflow_execution_items_failed']);
    }

    public function testNestedListsShareOneLimitInsteadOfMultiplyingIt(): void
    {
        $this->runLoop($this->nested(), [
            ['number' => 'A', 'lines' => [['sku' => 'hat'], ['sku' => 'bag']]],
            ['number' => 'B', 'lines' => [['sku' => 'cup']]],
        ], [], [LoopItems::CONFIG_LIMIT => 2]);
        self::assertSame(['1.1 A hat', '1.2 A bag', 'A: 2'], $this->log);
        self::assertSame('failed', $this->execution->getStatus());
        self::assertSame('failed', $this->steps->row('items', 1)['status']);
        self::assertStringContainsString('2', $this->steps->row('loop')['error']);
    }

    public function testAStopInsideAnInnerLoopClosesBothLoops(): void
    {
        $graph = $this->nested();
        $graph['steps']['note']['next'] = 'end';
        $graph['steps']['end'] = ['type' => 'stop'];
        $this->runLoop($graph, [['number' => 'A', 'lines' => [['sku' => 'hat'], ['sku' => 'cup']]]]);
        self::assertSame(['1.1 A hat'], $this->log);
        self::assertSame('complete', $this->execution->getStatus());
        self::assertSame('complete', $this->steps->row('items', 0)['status']);
        self::assertSame('complete', $this->steps->row('loop')['status']);
    }

    public function testAnInnerItemAddsItsOwnPositionAndRestoresItsParent(): void
    {
        $ctx = new ExecutionContext(new WorkflowExecutionStub('uuid', 7, 1));
        $ctx->enterItem(4, ['number' => 'A']);
        $ctx->enterItem(2, ['sku' => 'bag']);
        self::assertSame('uuid:mail:4:2', $ctx->getDedupeKey('mail'));
        self::assertSame('A', $ctx->resolvePath('loop.parent.number'));
        $ctx->leaveItem([]);
        self::assertSame('uuid:mail:4', $ctx->getDedupeKey('mail'));
        self::assertSame('A', $ctx->resolvePath('item.number'));
        self::assertNull($ctx->resolvePath('loop.parent'));
    }

    public function testEveryItemHasItsOwnDedupeKey(): void
    {
        $execution = new WorkflowExecutionStub('uuid', 7, 1);
        $ctx = new ExecutionContext($execution);
        $this->assertSame('uuid:mail', $ctx->getDedupeKey('mail'));
        $ctx->enterItem(4, []);
        $this->assertSame('uuid:mail:4', $ctx->getDedupeKey('mail'));
        $ctx->leaveItem([]);
        $this->assertSame('uuid:mail', $ctx->getDedupeKey('mail'));
    }

    /**
     * A configurable product is one item for the merchant, although Magento
     * stores the variant as a second one
     */
    public function testAConfigurableProductIsOneItem(): void
    {
        $definition = $this->definition();
        $definition['steps']['loop']['list'] = ' trigger.items ';
        $definition['steps']['note']['config']['line'] = 'note:{{ item.sku }}';
        $this->runLoop($definition, [
            ['item_id' => 7, 'parent_item_id' => null, 'sku' => 'M-RED'],
            ['item_id' => 8, 'parent_item_id' => 7, 'sku' => 'M-RED'],
            ['item_id' => 9, 'parent_item_id' => null, 'sku' => 'BAG'],
            ['item_id' => 10, 'parent_item_id' => 999, 'sku' => 'its parent is not in the list'],
        ]);

        $this->assertSame(
            ['note:M-RED', 'note:BAG', 'note:its parent is not in the list'],
            array_values(array_filter($this->log, static fn (string $line): bool => str_starts_with($line, 'note')))
        );
    }

    public function testStrictLoopsRefuseTheWholeOversizeListAndTheNextStep(): void
    {
        $definition = $this->definition();
        $definition['steps']['loop']['config'] = ['stop_on_overflow' => true];
        $this->runLoop($definition, ['A', 'B', 'C'], [], [LoopItems::CONFIG_LIMIT => 2]);
        $this->assertSame([], $this->log);
        $this->assertSame(WorkflowExecutionInterface::STATUS_FAILED, $this->execution->getStatus());
        $this->assertSame('failed', $this->steps->row('loop')['status']);
        $this->assertStringContainsString('3 items', $this->steps->row('loop')['error']);
        $this->assertStringContainsString('limit is 2', $this->steps->row('loop')['error']);
    }

    public function testStrictLoopsAcceptTheEntireListAtTheExactLimit(): void
    {
        $definition = $this->definition();
        $definition['steps']['loop']['config'] = ['stop_on_overflow' => true];
        $this->runLoop($definition, ['A', 'B'], [], [LoopItems::CONFIG_LIMIT => 2]);
        $this->assertSame('after:2 of 2', end($this->log));
        $this->assertSame('complete', $this->steps->row('loop')['status']);
    }

    public function testListIsCutAtTheLimitAndSaysSo(): void
    {
        $this->runLoop($this->definition(), ['A', 'B', 'C'], [], [LoopItems::CONFIG_LIMIT => 2]);

        $output = json_decode($this->steps->row('loop')['result'], true)['output'];
        $this->assertSame(2, $output['count']);
        $this->assertSame(3, $output['total']);
        $this->assertStringContainsString('3 items', $output['message']);
        $this->assertSame('after:2 of 3', end($this->log));
    }

    public function testFailActionEndsTheRunWithItsMessage(): void
    {
        $definition = $this->definition();
        $definition['steps']['mail']['action'] = 'test.fail';
        $this->runLoop($definition, ['A', 'B']);

        $this->assertSame(['note:1 A'], $this->log);
        $this->assertSame(WorkflowExecutionInterface::STATUS_FAILED, $this->execution->getStatus());
        $this->assertSame('failed', $this->steps->row('loop')['status']);
        $this->assertSame('Out of stock', $this->steps->row('loop')['error']);
        // The workflow did what it should
        $this->assertSame([], $this->circuitBreaker->runs);
    }

    public function testStopInsideALoopEndsTheRun(): void
    {
        $definition = $this->definition();
        $definition['steps']['mail'] = ['type' => 'stop'];
        $this->runLoop($definition, ['A', 'B']);

        $this->assertSame(['note:1 A'], $this->log);
        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
        $this->assertSame('complete', $this->steps->row('loop')['status']);
    }

    public function testAFailureThatMayGoAwayIsTriedOnceMore(): void
    {
        $tries = 0;
        $this->runLoop($this->definition(), ['A'], ['mail' => static function () use (&$tries): ActionResult {
            return ++$tries === 1 ? ActionResult::failure('Timeout', true) : ActionResult::success();
        }]);
        $this->assertSame(2, $tries);
        $this->assertSame('complete', $this->steps->row('mail', 0)['status']);
    }

    public function testActionsWorkOnTheRecordOfTheItem(): void
    {
        $definition = $this->definition();
        $definition['steps']['note']['action'] = 'test.order';
        $this->runLoop($definition, [
            ['record_type' => 'sales_order', 'entity_id' => 55],
            ['order_id' => 66, 'sku' => 'an item of an order'],
        ]);
        $this->assertSame('order 55', $this->log[0]);
        $this->assertSame('order 66', $this->log[2]);
    }

    /**
     * The order of a guest has no customer, and a record can be deleted any time
     */
    public function testAnItemWithoutTheRecordIsSkippedAndGoesOn(): void
    {
        $definition = $this->definition();
        $definition['steps']['note']['action'] = 'test.order';
        $this->runLoop($definition, [['order_id' => null], ['order_id' => 66]], [
            'mail' => static fn (): ActionResult => throw new MissingRecordException('Order 66 not found'),
        ]);

        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->execution->getStatus());
        $this->assertSame(
            ['status' => 'skipped', 'output' => ['reason' => 'This item has no order.']],
            json_decode($this->steps->row('note', 0)['result'], true)
        );
        $this->assertSame('order 66', $this->log[1]);
        $this->assertSame(
            ['status' => 'skipped', 'output' => ['reason' => 'Order 66 not found']],
            json_decode($this->steps->row('mail', 1)['result'], true)
        );
        $this->assertSame(0, json_decode($this->steps->row('loop')['result'], true)['output']['failed']);
    }

    public function testAnItemWhoseStepNeedsAnExtensionThatIsGoneFails(): void
    {
        $definition = $this->definition();
        $definition['steps']['mail']['action'] = 'gone.action';
        $this->runLoop($definition, ['A']);

        $this->assertSame('after:1 of 1', end($this->log));
        $this->assertStringContainsString('was removed (gone.action)', $this->steps->row('mail', 0)['error']);
    }

    public function testCancellingStopsBeforeTheNextItem(): void
    {
        $this->runLoop($this->definition(), ['A', 'B', 'C'], ['mail' => function (): ActionResult {
            // What the repository does when it finds the run cancelled
            $this->execution->setStatus(WorkflowExecutionInterface::STATUS_CANCELLED);
            return ActionResult::success();
        }]);

        $this->assertSame(['note:1 A', 'mail:1 A noted'], $this->log);
        $this->assertSame(WorkflowExecutionInterface::STATUS_CANCELLED, $this->execution->getStatus());
        $this->assertSame('skipped', $this->steps->row('loop')['status']);
        $this->assertSame('complete', $this->steps->row('mail', 0)['status']);
    }

    public function testKeepsWhatEveryItemUsedForThePageOfTheRun(): void
    {
        $this->runLoop($this->definition(), ['A', 'B']);

        $this->assertSame('{"line":"mail:2 B noted"}', $this->steps->row('mail', 1)['input']);
        $this->assertSame('{"line":"after:2 of 2"}', $this->steps->row('after')['input']);
    }

    public function testKeepsLongResultsOnlyWhileAStepMayNeedThem(): void
    {
        $orders = array_fill(0, 100, ['increment_id' => '000000012', 'customer_email' => 'a@example.com']);
        $seen = [];
        $this->runLoop($this->definition(), ['A', 'B', 'C'], [
            'note' => static fn (): ActionResult => ActionResult::success(['items' => $orders, 'count' => 100]),
            'mail' => function (string $line) use (&$seen): ActionResult {
                $seen[] = [
                    count((array) json_decode((string) ($this->steps->row('note', 0)['result'] ?? ''), true)['output']['items']),
                    strlen((string) $this->execution->getContext()) > 5000,
                ];
                return str_contains($line, 'B')
                    ? ActionResult::failure('No answer', false, ['body' => str_repeat('no ', 2000)])
                    : ActionResult::success();
            },
        ]);

        // The first item's results are cut after the second one
        $this->assertSame([[100, false], [100, false], [10, false]], $seen);
        foreach ([0, 1, 2] as $index) {
            $result = json_decode($this->steps->row('note', $index)['result'], true);
            $this->assertSame('success', $result['status']);
            $this->assertSame(100, $result['output']['count']);
            $this->assertSame([$orders[0], 'and 91 more'], [$result['output']['items'][0], $result['output']['items'][9]]);
        }
        $this->assertTrue(strlen($this->steps->row('mail', 1)['result']) < 300);
    }

    public function testKeepsNoRecordsForItemsThePageDoesNotShow(): void
    {
        $this->runLoop($this->definition(), array_fill(0, StepRows::LOOP_ITEMS_SHOWN + 1, 'A'), [
            'note' => static fn (): ActionResult => ActionResult::success([
                'items' => array_fill(0, 500, ['sku' => 'A-1']),
                'count' => 500,
            ]),
        ]);

        $output = static fn (string $json): array => json_decode($json, true)['output'];
        $lastShown = $output($this->steps->row('note', StepRows::LOOP_ITEMS_SHOWN - 1)['result']);
        $this->assertSame(10, count($lastShown['items']));
        $this->assertSame(['count' => 500], $output($this->steps->row('note', StepRows::LOOP_ITEMS_SHOWN)['result']));
    }

    public function testBranchInsideALoopFollowsItsEdgePerItem(): void
    {
        $definition = $this->definition();
        $definition['steps']['loop']['body'] = 'check';
        $definition['steps']['check'] = [
            'type' => 'branch',
            'conditions_serialized' => 'no',
            'on_true' => 'note',
            'on_false' => 'mail',
        ];
        $this->runLoop($definition, ['A']);
        $this->assertSame(['mail:1 A ', 'after:1 of 1'], $this->log);
        $this->assertSame('{"result":false}', $this->steps->row('check', 0)['result']);
    }

    public function testStepsThatWaitEndTheRunInsteadOfParkingIt(): void
    {
        $definition = $this->definition();
        $definition['steps']['mail'] = ['type' => 'delay', 'config' => ['duration' => 'PT1H']];
        $this->runLoop($definition, ['A']);
        $this->assertSame(WorkflowExecutionInterface::STATUS_FAILED, $this->execution->getStatus());
    }

    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function definition(): array
    {
        return [
            'schema' => 5,
            'entry' => 'loop',
            'steps' => [
                'loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'note', 'next' => 'after'],
                'note' => [
                    'type' => 'action',
                    'action' => 'test.note',
                    'config' => ['line' => 'note:{{ loop.index }} {{ item }}'],
                    'next' => 'mail',
                ],
                'mail' => [
                    'type' => 'action',
                    'action' => 'test.mail',
                    'config' => ['line' => 'mail:{{ loop.index }} {{ item }} {{ steps.note.text }}'],
                    'next' => null,
                ],
                'after' => [
                    'type' => 'action',
                    'action' => 'test.after',
                    'config' => ['line' => 'after:{{ steps.loop.count }} of {{ steps.loop.total }}{{ steps.note.text }}'],
                    'next' => null,
                ],
            ],
        ];
    }

    /**
     * @param array<string, \Closure> $behavior
     * @param array<string, mixed> $config
     */
    private function runLoop(array $definition, mixed $list, array $behavior = [], array $config = []): void
    {
        $this->newRun($definition, $list);
        $this->executor($behavior, $config)->execute(101);
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function newRun(array $definition, mixed $list): void
    {
        $this->execution = new WorkflowExecutionStub('exec-uuid', 7, 1);
        $this->execution->setExecutionId(101);
        $this->execution->setWorkflowId(42);
        $this->execution->setDefinitionSnapshot((string) json_encode($definition));
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_PENDING);
        $this->execution->setContext((string) json_encode([
            'trigger' => ['items' => $list],
            'steps' => [],
            'workflow' => ['entity_type' => 'sales_order'],
        ]));
    }

    private function eventManager(): EventManagerInterface
    {
        return new class ($this->events) implements EventManagerInterface {
            public function __construct(private array &$events)
            {
            }

            public function dispatch($eventName, array $data = [])
            {
                $this->events[$eventName][] = $data['error'] ?? '';
            }
        };
    }

    private function executionRepository(): WorkflowExecutionRepositoryInterface
    {
        return new class ($this->execution) implements WorkflowExecutionRepositoryInterface {
            public function __construct(private readonly WorkflowExecutionInterface $execution)
            {
            }

            public function save(WorkflowExecutionInterface $execution): WorkflowExecutionInterface
            {
                return $execution;
            }

            public function getById(int $executionId): WorkflowExecutionInterface
            {
                return $this->execution;
            }

            public function getByUuid(string $uuid): WorkflowExecutionInterface
            {
                return $this->execution;
            }

            public function getList(
                \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
            ): \Magento\Framework\Api\SearchResultsInterface {
                throw new \RuntimeException('not used');
            }
        };
    }

    private function executor(array $behavior = [], array $config = []): Executor
    {
        $repository = $this->executionRepository();
        $workflows = new class implements WorkflowRepositoryInterface {
            public function save(WorkflowInterface $workflow): WorkflowInterface
            {
                return $workflow;
            }

            public function getById(int $workflowId): WorkflowInterface
            {
                throw new NoSuchEntityException();
            }

            public function getList(
                \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
            ): \Magento\Framework\Api\SearchResultsInterface {
                throw new \RuntimeException('not used');
            }

            public function delete(WorkflowInterface $workflow): bool
            {
                return true;
            }

            public function deleteById(int $workflowId): bool
            {
                return true;
            }
        };
        $scopeConfig = new StubScopeConfig($config);
        $line = fn (string $code): LoopTestAction => new LoopTestAction($this, $behavior[$code] ?? null);

        return ExecutorFactory::create(
            $repository,
            $workflows,
            new StubConditionEvaluator(['no' => false]),
            new ActionPool([
                'test.note' => $line('note'),
                'test.mail' => $line('mail'),
                'test.after' => $line('after'),
                'test.fail' => new LoopTestFailAction(),
                'test.order' => new LoopTestOrderAction($this),
            ]),
            $this->steps,
            $this->eventManager(),
            $this->circuitBreaker,
            $scopeConfig
        );
    }
}

/** Logs its "line" and returns a text for the next step */
class LoopTestAction implements ActionInterface
{
    public function __construct(private readonly ExecutorLoopTest $test, private readonly ?\Closure $behavior)
    {
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $this->test->log[] = $config['line'];
        return $this->behavior !== null
            ? ($this->behavior)($config['line'])
            : ActionResult::success(['text' => 'noted']);
    }
}

class LoopTestFailAction implements ActionInterface, EndsRunInterface
{
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return ActionResult::failure('Out of stock');
    }
}

class LoopTestOrderAction implements ActionInterface, ActionMetadataInterface
{
    public function __construct(private readonly ExecutorLoopTest $test)
    {
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $this->test->log[] = 'order ' . $ctx->getEntityId();
        return ActionResult::success();
    }

    public function getCode(): string
    {
        return 'test.order';
    }

    public function getLabel(): string
    {
        return 'Order';
    }

    public function getGroup(): string
    {
        return 'Test';
    }

    public function getApplicableEntities(): array
    {
        return ['sales_order'];
    }

    public function getConfigForm(): array
    {
        return [];
    }

    public function getAclResource(): ?string
    {
        return null;
    }
}
