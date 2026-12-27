<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\DryRun;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\DryRun\TraceStepStatus;
use MageOS\Workflows\Model\DryRun\Walker;
use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Secrets\RedactingSecretsProvider;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Variable\VariableResolver;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubConditionEvaluator;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubRecordsAction;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubSimulateableAction;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

/**
 * Table-driven routing-equivalence tests for the dry-run walker — the primary
 * layer-1 divergence control (discovery §5): for each step type × edge outcome,
 * the walker's edge selection must match what production routing would take.
 * Both the walker and the executor read the same {@see Definition::getStepEdges}
 * helper, so this pins the selection logic that sits on top of it.
 */
class WalkerTest extends TestCase
{
    /**
     * @param array $steps
     * @param array<string, \MageOS\Workflows\Api\ActionInterface> $actions
     * @param array<string, bool> $conditionResults
     * @param string[] $throwFor
     * @param array<string, DataObject> $entities
     * @return array{steps: TraceStep[], truncated: bool}
     */
    private function walk(
        array $steps,
        string $entry,
        array $actions = [],
        array $conditionResults = [],
        array $throwFor = [],
        array $entities = [],
        int $entityId = 1,
        ?VariableResolver $resolver = null,
        ?DelayCalculator $delayCalculator = null,
        int $maxDistinctSteps = 200,
        ?SecretMask $secretMask = null,
        ?SimulatedChanges $simulatedChanges = null
    ): array {
        $walker = $this->walker(
            $actions,
            new StubConditionEvaluator($conditionResults, $throwFor),
            new StubHydrationProvider($entities),
            $resolver,
            $delayCalculator,
            $simulatedChanges,
            $secretMask
        );
        $definition = Definition::fromArray(['schema' => 3, 'entry' => $entry, 'steps' => $steps]);
        $ctx = new ExecutionContext(
            new WorkflowExecutionStub('dry-run', $entityId, 0),
            ['entity_id' => $entityId],
            [],
            ['entity_type' => 'sales_order'],
            true
        );
        return $walker->walk($definition, $ctx, 'sales_order', $entry, $maxDistinctSteps);
    }

    /**
     * @param array<string, \MageOS\Workflows\Api\ActionInterface> $actions
     */
    private function walker(
        array $actions,
        ?StubConditionEvaluator $conditionEvaluator = null,
        ?StubHydrationProvider $hydrationProvider = null,
        ?VariableResolver $resolver = null,
        ?DelayCalculator $delayCalculator = null,
        ?SimulatedChanges $simulatedChanges = null,
        ?SecretMask $secretMask = null,
        ?StubRecordAccess $recordAccess = null
    ): Walker {
        return new Walker(
            $conditionEvaluator ?? new StubConditionEvaluator(),
            $hydrationProvider ?? new StubHydrationProvider(),
            $resolver ?? new StubVariableResolver(),
            new ActionPool($actions),
            $delayCalculator ?? new DelayCalculator(),
            new StubScopeConfig(['general/locale/timezone' => 'UTC']),
            new LoopItems(new StubScopeConfig()),
            new StubTriggerRegistry(['sales.order.created' => ['label' => 'Order Created']]),
            $simulatedChanges ?? new SimulatedChanges(),
            new StubTimezone(),
            $recordAccess ?? new StubRecordAccess(),
            $secretMask ?? new SecretMask()
        );
    }

    /**
     * @param TraceStep[] $steps
     * @return array<string, TraceStep>
     */
    private function byKey(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[$step->getStepKey()] = $step;
        }
        return $out;
    }

    public function testLinearActionThenStop(): void
    {
        $result = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'a.b', 'next' => 's2'],
                's2' => ['type' => 'stop'],
            ],
            's1',
            ['a.b' => new StubSimulateableAction('a.b')]
        );

        $this->assertCount(2, $result['steps']);
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_RUN, $byKey['s1']->getStatus());
        $this->assertSame('next', $byKey['s1']->getEdgeTaken());
        $this->assertSame(['p1'], $byKey['s1']->getPathIds());
        $this->assertSame(TraceStepStatus::WOULD_RUN, $byKey['s2']->getStatus());
        $this->assertSame('would run a.b', $byKey['s1']->getWould());
    }

    public function testActionSimulateFailureDoesNotStopWalkAndFlagsDownstream(): void
    {
        $result = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'bad', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'good', 'next' => null],
            ],
            's1',
            [
                'bad' => new StubSimulateableAction('bad', ActionResult::failure('boom')),
                'good' => new StubSimulateableAction('good'),
            ]
        );

        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['s1']->getStatus());
        // The walk continued so every problem surfaces; s2 is production-unreachable.
        $this->assertSame(TraceStepStatus::PRODUCTION_STOPS_HERE, $byKey['s2']->getStatus());
    }

    public function testAnActionCanNotShowAStoredKey(): void
    {
        $mask = new SecretMask();
        $mask->remember('token', 's3cr3t-key');
        $steps = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'ok', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'bad', 'next' => 's3'],
                's3' => ['type' => 'action', 'action' => 'broken', 'next' => null],
            ],
            's1',
            [
                'ok' => new StubSimulateableAction(
                    'ok',
                    ActionResult::success(['would' => 'Send s3cr3t-key', 'sent' => 's3cr3t-key'])
                ),
                'bad' => new StubSimulateableAction('bad', ActionResult::failure('s3cr3t-key is wrong')),
                'broken' => new StubSimulateableAction('broken', null, new \RuntimeException('s3cr3t-key broke')),
            ],
            secretMask: $mask
        )['steps'];

        $this->assertSame(
            ['Send ***token***', 'Would fail: ***token*** is wrong', 'Would fail: ***token*** broke'],
            array_map(static fn (TraceStep $step) => $step->getWould(), $steps)
        );
        $this->assertSame(['sent' => '***token***'], $steps[0]->getOutput());
    }

    public function testActionSimulateSkippedMapsToSkipped(): void
    {
        $result = $this->walk(
            ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]],
            's1',
            ['a.b' => new StubSimulateableAction('a.b', ActionResult::skipped('nothing to do'))]
        );
        $this->assertSame(TraceStepStatus::SKIPPED, $result['steps'][0]->getStatus());
    }

    public function testNonSimulateableActionRunsWithBadge(): void
    {
        $result = $this->walk(
            ['s1' => ['type' => 'action', 'action' => 'legacy', 'next' => null]],
            's1',
            ['legacy' => new StubAction('legacy')]
        );
        $this->assertSame(TraceStepStatus::WOULD_RUN, $result['steps'][0]->getStatus());
        $this->assertStringContainsString('can\'t show what this step does', $result['steps'][0]->getNotes()[0]);
    }

    public function testLaterStepsSeeWhatEarlierStepsReturn(): void
    {
        $unsimulated = new class ('x') extends StubAction implements DescribesOutputInterface {
            public function getOutputFields(): array
            {
                return ['number' => 'Invoice number'];
            }
        };
        $result = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'get', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'invoice', 'next' => 's3'],
                's3' => ['type' => 'action', 'action' => 'note', 'config' => [
                    'text' => '{{ steps.s1.total }} {{ steps.s2.number }}',
                ], 'next' => null],
            ],
            's1',
            [
                'get' => new StubSimulateableAction('get', ActionResult::success(['would' => 'x', 'total' => 5])),
                'invoice' => $unsimulated,
                'note' => new StubSimulateableAction('note'),
            ]
        );
        $steps = $this->byKey($result['steps']);

        $this->assertSame(['total' => 5], $steps['s1']->getOutput());
        $this->assertSame('5 [Invoice number]', $steps['s3']->getConfig()['text']);
    }

    public function testATestWalkHidesTheOldCountOnlyOnTheWaitingBranch(): void
    {
        $log = ['type' => 'action', 'action' => 'note', 'config' => ['text' => 'Count {{ steps.get.count }}'], 'next' => null];
        $result = $this->walk([
            'get' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'branch'],
            'branch' => ['type' => 'branch', 'conditions_serialized' => 'yes', 'on_true' => 'hold', 'on_false' => 'now'],
            'hold' => ['type' => 'delay', 'config' => ['duration' => 'P1D', 'follow_changes' => true], 'next' => 'then'],
            'then' => $log,
            'now' => $log,
        ], 'get', [
            'data.find_orders' => new StubSimulateableAction('data.find_orders', ActionResult::success(['count' => 9])),
            'note' => new StubSimulateableAction('note'),
        ], ['yes' => true]);
        $steps = $this->byKey($result['steps']);
        self::assertSame('Count 9', $steps['now']->getConfig()['text']);
        self::assertFalse(str_contains($steps['then']->getConfig()['text'], '9'));
    }

    public function testATextNamesTheValueOfAStepThatIsNotSetUpYet(): void
    {
        $coupon = new class ('coupon', ActionResult::failure('No rule')) extends StubSimulateableAction implements
            DescribesOutputInterface {
            public function getOutputFields(): array
            {
                return ['code' => 'New coupon code'];
            }
        };
        $result = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'coupon', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'note', 'config' => [
                    'text' => 'Your code: {{ steps.s1.code }}',
                ], 'next' => null],
            ],
            's1',
            ['coupon' => $coupon, 'note' => new StubSimulateableAction('note')]
        );

        $this->assertSame(
            'Your code: [New coupon code]',
            $this->byKey($result['steps'])['s2']->getConfig()['text']
        );
    }

    public function testSaysThatEarlierStepsCanMakeADifference(): void
    {
        $steps = [
            'hold' => ['type' => 'action', 'action' => 'hold', 'next' => 'release'],
            'release' => ['type' => 'action', 'action' => 'release', 'next' => null],
        ];
        $getNotes = function (string $entity) use ($steps): array {
            $release = new class ('release', 'Release', null, ['sales_order']) extends StubAction implements
                SimulateableActionInterface {
                public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
                {
                    return ActionResult::skipped('It isn\'t on hold');
                }
            };
            $result = $this->walk($steps, 'hold', [
                'hold' => new StubAction('hold', 'Hold', null, [$entity]),
                'release' => $release,
            ]);
            return $this->byKey($result['steps'])['release']->getNotes();
        };

        $this->assertStringContainsString('A test changes nothing', $getNotes('sales_order')[0]);
        $this->assertSame([], $getNotes('customer'));
    }

    public function testASkippedActionSaysWhy(): void
    {
        $result = $this->walk(
            ['s1' => ['type' => 'action', 'action' => 'a', 'next' => null]],
            's1',
            ['a' => new StubSimulateableAction('a', ActionResult::skipped('already paid'))]
        );
        $this->assertSame('Would do nothing: already paid', $result['steps'][0]->getWould());
    }

    public function testUnknownActionCodeFailsAndStopsProduction(): void
    {
        $result = $this->walk(
            [
                's1' => ['type' => 'action', 'action' => 'missing', 'next' => 's2'],
                's2' => ['type' => 'stop'],
            ],
            's1'
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['s1']->getStatus());
        $this->assertSame(TraceStepStatus::PRODUCTION_STOPS_HERE, $byKey['s2']->getStatus());
    }

    public function testBranchTrueTakesOnTrueEdge(): void
    {
        $result = $this->walk(
            [
                'b' => ['type' => 'branch', 'conditions_serialized' => '{"t":1}', 'revalidate_entity' => false, 'on_true' => 'y', 'on_false' => 'n'],
                'y' => ['type' => 'stop'],
                'n' => ['type' => 'stop'],
            ],
            'b',
            [],
            ['{"t":1}' => true]
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame('on_true', $byKey['b']->getEdgeTaken());
        $this->assertTrue(isset($byKey['y']));
        $this->assertFalse(isset($byKey['n']));
        $this->assertSame(true, $byKey['b']->getCondition()['result']);
    }

    public function testBranchFalseTakesOnFalseEdge(): void
    {
        $result = $this->walk(
            [
                'b' => ['type' => 'branch', 'conditions_serialized' => '{"t":1}', 'revalidate_entity' => false, 'on_true' => 'y', 'on_false' => 'n'],
                'y' => ['type' => 'stop'],
                'n' => ['type' => 'stop'],
            ],
            'b',
            [],
            ['{"t":1}' => false]
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame('on_false', $byKey['b']->getEdgeTaken());
        $this->assertFalse(isset($byKey['y']));
        $this->assertTrue(isset($byKey['n']));
    }

    public function testBranchEmptyConditionsTakesOnTrue(): void
    {
        $result = $this->walk(
            [
                'b' => ['type' => 'branch', 'conditions_serialized' => '', 'on_true' => 'y', 'on_false' => null],
                'y' => ['type' => 'stop'],
            ],
            'b'
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame('on_true', $byKey['b']->getEdgeTaken());
        $this->assertNull($byKey['b']->getCondition());
    }

    public function testBranchUnevaluableExploresBothEdges(): void
    {
        $result = $this->walk(
            [
                'b' => ['type' => 'branch', 'conditions_serialized' => '{"bad":1}', 'on_true' => 'y', 'on_false' => 'n'],
                'y' => ['type' => 'stop'],
                'n' => ['type' => 'stop'],
            ],
            'b',
            [],
            [],
            ['{"bad":1}']
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['b']->getStatus());
        $this->assertNull($byKey['b']->getEdgeTaken());
        $this->assertTrue(isset($byKey['y']));
        $this->assertTrue(isset($byKey['n']));
    }

    public function testBranchRevalidateMissingEntityExploresBothEdges(): void
    {
        // revalidate_entity true + a vanished entity: production silently follows
        // the false edge; dry-run flags it and explores both.
        $result = $this->walk(
            [
                'b' => [
                    'type' => 'branch',
                    'conditions_serialized' => '{"t":1}',
                    'revalidate_entity' => true,
                    'on_true' => 'y',
                    'on_false' => 'n',
                ],
                'y' => ['type' => 'stop'],
                'n' => ['type' => 'stop'],
            ],
            'b',
            [],
            ['{"t":1}' => true],
            [],
            [] // no entities registered => vanished
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['b']->getStatus());
        $this->assertTrue(isset($byKey['y']));
        $this->assertTrue(isset($byKey['n']));
    }

    public function testSwitchMatchedCaseTakesCaseEdge(): void
    {
        $result = $this->walk(
            [
                'sw' => [
                    'type' => 'switch',
                    'revalidate_entity' => false,
                    'cases' => [
                        ['key' => 'us', 'conditions_serialized' => '{"us":1}', 'next' => 'us_note'],
                        ['key' => 'eu', 'conditions_serialized' => '{"eu":1}', 'next' => 'eu_note'],
                    ],
                    'default' => 'row_note',
                ],
                'us_note' => ['type' => 'stop'],
                'eu_note' => ['type' => 'stop'],
                'row_note' => ['type' => 'stop'],
            ],
            'sw',
            [],
            ['{"us":1}' => false, '{"eu":1}' => true]
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame('case:eu', $byKey['sw']->getEdgeTaken());
        $this->assertTrue(isset($byKey['eu_note']));
        $this->assertFalse(isset($byKey['us_note']));
        $this->assertFalse(isset($byKey['row_note']));
    }

    public function testNamesThePathASwitchTakes(): void
    {
        foreach ([
            ['key' => '5_stars'],
            ['key' => 'path_1', 'label' => '5 stars'],
        ] as $case) {
            $result = $this->walk(
                ['sw' => [
                    'type' => 'switch',
                    'revalidate_entity' => false,
                    'cases' => [$case + ['conditions_serialized' => '{"five":1}', 'next' => null]],
                    'default' => null,
                ]],
                'sw',
                [],
                ['{"five":1}' => true]
            );
            $this->assertSame('Goes on with "5 stars".', $result['steps'][0]->getWould());
        }
    }

    public function testSwitchNoMatchTakesDefault(): void
    {
        $result = $this->walk(
            [
                'sw' => [
                    'type' => 'switch',
                    'revalidate_entity' => false,
                    'cases' => [
                        ['key' => 'us', 'conditions_serialized' => '{"us":1}', 'next' => 'us_note'],
                    ],
                    'default' => 'row_note',
                ],
                'us_note' => ['type' => 'stop'],
                'row_note' => ['type' => 'stop'],
            ],
            'sw',
            [],
            ['{"us":1}' => false]
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame('default', $byKey['sw']->getEdgeTaken());
        $this->assertTrue(isset($byKey['row_note']));
    }

    public function testSwitchUnevaluableCaseExploresEveryEdge(): void
    {
        $result = $this->walk(
            [
                'sw' => [
                    'type' => 'switch',
                    'revalidate_entity' => false,
                    'cases' => [
                        ['key' => 'us', 'conditions_serialized' => '{"bad":1}', 'next' => 'us_note'],
                        ['key' => 'eu', 'conditions_serialized' => '{"eu":1}', 'next' => 'eu_note'],
                    ],
                    'default' => 'row_note',
                ],
                'us_note' => ['type' => 'stop'],
                'eu_note' => ['type' => 'stop'],
                'row_note' => ['type' => 'stop'],
            ],
            'sw',
            [],
            [],
            ['{"bad":1}']
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['sw']->getStatus());
        $this->assertTrue(isset($byKey['us_note']));
        $this->assertTrue(isset($byKey['eu_note']));
        $this->assertTrue(isset($byKey['row_note']));
    }

    public function testWaitFansOutToBothEdges(): void
    {
        $result = $this->walk(
            [
                'w' => [
                    'type' => 'wait',
                    'config' => ['event' => 'sales.order.created', 'timeout' => 'PT4H'],
                    'on_event' => 'e',
                    'on_timeout' => 't',
                ],
                'e' => ['type' => 'stop'],
                't' => ['type' => 'stop'],
            ],
            'w'
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertSame(TraceStepStatus::WOULD_RUN, $byKey['w']->getStatus());
        $this->assertNull($byKey['w']->getEdgeTaken());
        $this->assertTrue(isset($byKey['e']));
        $this->assertTrue(isset($byKey['t']));
        $this->assertNotNull($byKey['w']->getTiming());
        $this->assertStringContainsString('Would wait for "Order Created" until', (string) $byKey['w']->getWould());
    }

    public function testWaitSharedTailRenderedOnceCarryingBothPathIds(): void
    {
        // on_event and on_timeout reconverge on 'tail'; the tail is emitted once
        // and accumulates both path ids (rejoin dedupe, discovery §4).
        $result = $this->walk(
            [
                'w' => [
                    'type' => 'wait',
                    'config' => ['event' => 'e.x', 'timeout' => 'PT1H'],
                    'on_event' => 'tail',
                    'on_timeout' => 'tail',
                ],
                'tail' => ['type' => 'action', 'action' => 'a.b', 'next' => null],
            ],
            'w',
            ['a.b' => new StubSimulateableAction('a.b')]
        );
        // Exactly two distinct steps: the wait and the single shared tail.
        $this->assertCount(2, $result['steps']);
        $byKey = $this->byKey($result['steps']);
        $this->assertCount(2, $byKey['tail']->getPathIds());
    }

    public function testAConditionSaysWhenItLookedAtTheDataFromBefore(): void
    {
        $record = '{"type":"X","attribute":"status"}';
        $value = (string) json_encode(['type' => CompareValue::class]);
        $steps = [
            'first' => ['type' => 'branch', 'conditions_serialized' => $record, 'on_true' => 'pay', 'on_false' => null],
            'pay' => ['type' => 'action', 'action' => 'pay', 'next' => 'then'],
            'then' => ['type' => 'branch', 'conditions_serialized' => $record, 'on_true' => 'values', 'on_false' => null],
            'values' => ['type' => 'branch', 'conditions_serialized' => $value, 'on_true' => null, 'on_false' => null],
        ];
        $result = $this->walk(
            $steps,
            'first',
            ['pay' => new StubAction('pay', 'Pay', null, ['sales_order'])],
            entities: ['sales_order:1' => new DataObject()]
        );

        $this->assertSame(
            ['first' => false, 'pay' => false, 'then' => true, 'values' => false],
            array_map(static fn (TraceStep $step): bool => $step->isStale(), $this->byKey($result['steps']))
        );
    }

    public function testWaitingTimesOnAPathAddUp(): void
    {
        $ask = ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P2D'], 'on_rejected' => null];
        $steps = $this->byKey($this->walk([
            'me' => $ask + ['on_approved' => 'colleague', 'on_timeout' => null],
            'colleague' => $ask + ['on_approved' => 'pause', 'on_timeout' => null],
            'pause' => ['type' => 'delay', 'config' => ['duration' => 'P1D'], 'next' => null],
        ], 'me')['steps']);
        $days = array_map(static fn (TraceStep $step): float => round(
            (strtotime($step->getTiming()['resume_at'] . ' UTC') - time()) / 86400,
            1
        ), $steps);

        $this->assertEquals(['me' => 2, 'colleague' => 4, 'pause' => 5], $days);
    }

    public function testDelayAnnotatesTimingAndDelegatesToDelayCalculator(): void
    {
        $spy = new class extends DelayCalculator {
            public int $calls = 0;
            public function computeResumeAt(\DateTimeImmutable $nowUtc, array $config, string $timezone, int $maxDays): array
            {
                $this->calls++;
                return parent::computeResumeAt($nowUtc, $config, $timezone, $maxDays);
            }
        };
        $result = $this->walk(
            [
                'd' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null],
            ],
            'd',
            [],
            [],
            [],
            [],
            1,
            null,
            $spy
        );
        $this->assertSame(1, $spy->calls);
        $timing = $result['steps'][0]->getTiming();
        $this->assertNotNull($timing);
        $this->assertSame('UTC', $timing['timezone']);
        $this->assertFalse($timing['clamped']);
    }

    public function testSecretsAreRedactedInInterpolatedConfig(): void
    {
        $action = new StubSimulateableAction('notify.webhook');
        $resolver = new StubVariableResolver(new RedactingSecretsProvider(new SecretsProviderStub(['fraud_hmac' => 'super-secret'])));
        $result = $this->walk(
            [
                's1' => [
                    'type' => 'action',
                    'action' => 'notify.webhook',
                    'config' => ['url' => 'https://hooks/{{ secrets.fraud_hmac }}'],
                    'next' => null,
                ],
            ],
            's1',
            ['notify.webhook' => $action],
            [],
            [],
            [],
            1,
            $resolver
        );
        $config = $result['steps'][0]->getConfig();
        $this->assertSame('https://hooks/***fraud_hmac***', $config['url']);
        // The redaction reached the action too — never the real value.
        $this->assertSame('https://hooks/***fraud_hmac***', $action->lastConfig['url']);
    }

    public function testShowsATextForAnAiWithoutItsMarks(): void
    {
        $action = new class ('ai.ask') extends StubSimulateableAction implements ConfigFieldTypesInterface {
            public function getConfigFieldTypes(): array
            {
                return ['question' => self::PROMPT];
            }
        };
        $step = ['type' => 'action', 'action' => 'ai.ask', 'config' => ['question' => 'Order {{ trigger.entity_id }}?']];
        $result = $this->walk(['s1' => $step + ['next' => null]], 's1', ['ai.ask' => $action]);

        $this->assertSame('Order <data>1</data>?', $action->lastConfig['question']);
        $this->assertSame('Order 1?', $result['steps'][0]->getConfig()['question']);
    }

    public function testAnOversizedListStopsThePreviewBeforeTheBodyOrTheNextStep(): void
    {
        $result = $this->walk(
            [
                'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
                'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'mail', 'next' => 'after',
                    'config' => ['stop_on_overflow' => true]],
                'mail' => ['type' => 'action', 'action' => 'a.b'],
                'after' => ['type' => 'action', 'action' => 'a.b'],
            ],
            'find',
            ['a.b' => new StubSimulateableAction('a.b'),
                'data.find_orders' => new StubRecordsAction(array_fill(0, 1001, ['entity_id' => 1]))]
        );
        self::assertCount(2, $result['steps']);
        self::assertSame(TraceStepStatus::WOULD_FAIL, $result['steps'][1]->getStatus());
        self::assertStringContainsString('1001 items', $result['steps'][1]->getError());
    }

    public function testLoopShowsItsStepsForTheFirstItemsAndContinues(): void
    {
        $orders = array_map(static fn (int $id): array => ['entity_id' => $id], range(1, 12));
        $result = $this->walk(
            [
                'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
                'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'mail', 'next' => 'after'],
                'mail' => ['type' => 'action', 'action' => 'a.b', 'config' => ['to' => '{{ item.entity_id }}']],
                'after' => ['type' => 'action', 'action' => 'a.b', 'config' => ['n' => '{{ steps.loop.count }}']],
            ],
            'find',
            ['a.b' => new StubSimulateableAction('a.b'), 'data.find_orders' => new StubRecordsAction($orders)]
        );

        $steps = $result['steps'];
        $this->assertSame(
            ['find', 'loop', ...array_fill(0, 10, 'mail'), 'after'],
            array_map(static fn (TraceStep $step): string => $step->getStepKey(), $steps)
        );
        $this->assertNull($steps[1]->getIteration());
        $this->assertSame(0, $steps[2]->getIteration());
        $this->assertSame(9, $steps[11]->getIteration());
        $this->assertSame(['to' => '10'], $steps[11]->getConfig());
        $this->assertSame(['n' => '12'], $steps[12]->getConfig());
        $this->assertNull($steps[12]->getIteration());
        $this->assertSame(['p1'], $steps[2]->getPathIds());
    }

    public function testPreviewKeepsBothPositionsAndRestoresTheOrderAfterItsLines(): void
    {
        $items = [
            ['number' => 'A', 'lines' => [['sku' => 'cup'], ['sku' => 'pen']]],
            ['number' => 'B', 'lines' => [['sku' => 'hat']]],
        ];
        $result = $this->walk([
            'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'orders'],
            'orders' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'lines', 'next' => null],
            'lines' => ['type' => 'foreach', 'list' => 'item.lines', 'body' => 'line', 'next' => 'done'],
            'line' => ['type' => 'action', 'action' => 'a.b', 'config' => ['s' => '{{ loop.parent.number }} {{ item.sku }}']],
            'done' => ['type' => 'action', 'action' => 'a.b', 'config' => ['s' => '{{ item.number }} {{ steps.lines.count }}']],
        ], 'find', ['a.b' => new StubSimulateableAction('a.b'), 'data.find_orders' => new StubRecordsAction($items)]);
        $steps = array_map(static fn (TraceStep $s): array => $s->toArray(), $result['steps']);
        self::assertSame(['A cup', 'A pen', 'A 2', 'B hat', 'B 1'], array_column(array_column($steps, 'config'), 's'));
        self::assertSame([0, 0, 1], array_column($steps, 'parent_iteration'));
        self::assertSame([null, null, 0, 0, 1, 0, 1, 0, 1], array_column($steps, 'iteration'));
    }

    public function testStopInALoopEndsTheRun(): void
    {
        $result = $this->walk(
            [
                'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
                'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'end', 'next' => 'after'],
                'end' => ['type' => 'stop'],
                'after' => ['type' => 'action', 'action' => 'a.b'],
            ],
            'find',
            [
                'a.b' => new StubSimulateableAction('a.b'),
                'data.find_orders' => new StubRecordsAction([['entity_id' => 1], ['entity_id' => 2]]),
            ]
        );
        $this->assertSame(
            ['find', 'loop', 'end'],
            array_map(static fn (TraceStep $step): string => $step->getStepKey(), $result['steps'])
        );
        $this->assertNull($result['steps'][1]->getEdgeTaken());
    }

    public function testLoopWithoutItemsContinuesAndSaysWhy(): void
    {
        $result = $this->walk(
            [
                'loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'mail', 'next' => 'after'],
                'mail' => ['type' => 'action', 'action' => 'a.b'],
                'after' => ['type' => 'stop'],
            ],
            'loop',
            ['a.b' => new StubSimulateableAction('a.b')]
        );
        $this->assertCount(2, $result['steps']);
        $this->assertSame(['The list "trigger.items" was empty.'], $result['steps'][0]->getNotes());
    }

    public function testAnItemWithoutTheRecordIsSkipped(): void
    {
        $gone = new StubSimulateableAction('gone', null, new MissingRecordException('Customer 5 is gone'));
        $steps = ['gone' => ['type' => 'action', 'action' => 'gone', 'next' => null]];
        $loop = ['loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'gone', 'next' => null]];
        $find = ['find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop']];
        $actions = ['gone' => $gone, 'data.find_orders' => new StubRecordsAction([['entity_id' => 1]])];

        $inLoop = $this->byKey($this->walk($find + $loop + $steps, 'find', $actions)['steps'])['gone'];
        $this->assertSame(TraceStepStatus::SKIPPED, $inLoop->getStatus());
        $this->assertStringContainsString('Customer 5 is gone', $inLoop->getWould());

        $alone = $this->byKey($this->walk($steps, 'gone', $actions)['steps'])['gone'];
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $alone->getStatus());
    }

    /**
     * The workflow has no record, or one the person may see. The step works on an order all the same.
     */
    public function testShowsTheRecordOfAStepOnlyToWhoMaySeeIt(): void
    {
        $action = new class ('hold', 'Hold', null, ['sales_order']) extends StubAction implements
            SimulateableActionInterface {
            public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success(['would' => 'hold order ' . $ctx->getEntityId()]);
            }
        };
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'loop', 'steps' => [
            'loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'inside', 'next' => 'behind'],
            'inside' => ['type' => 'action', 'action' => 'hold', 'next' => null],
            'behind' => ['type' => 'action', 'action' => 'hold', 'next' => null],
        ]]);
        $create = static fn (): ExecutionContext => new ExecutionContext(
            new WorkflowExecutionStub('dry-run', 9, 0),
            ['items' => [['order_id' => 5]]],
            [],
            [],
            true
        );
        foreach (['Would fail: You don\'t have permission to see these records.' => ['sales_order'], '' => []] as $error => $denied) {
            $walker = $this->walker(['hold' => $action], recordAccess: new StubRecordAccess(true, $denied));
            $steps = $this->byKey($walker->walk($definition, $create(), 'none', 'loop', 200)['steps']);

            $this->assertSame($error ?: 'hold order 5', $steps['inside']->getWould());
            $this->assertSame($error ?: 'hold order 9', $steps['behind']->getWould());
        }

        $walker = $this->walker(['hold' => $action], recordAccess: new StubRecordAccess(true, ['sales_order']));
        foreach (['inside', 'behind'] as $stepKey) {
            try {
                $walker->walkTo($stepKey, $definition, $create(), 'none');
                $this->fail('An email of this step would show the order');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('permission', $e->getMessage());
            }
        }
    }

    public function testAFailingItemDoesNotStopTheRunAfterTheLoop(): void
    {
        $result = $this->walk(
            [
                'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'bad', 'next' => 'after'],
                'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
                'bad' => ['type' => 'action', 'action' => 'bad', 'next' => null],
                'after' => ['type' => 'action', 'action' => 'a.b', 'config' => [
                    'n' => '{{ steps.loop.failed }} {{ steps.loop.errors | map: "error" | first }}',
                ]],
            ],
            'find',
            [
                'a.b' => new StubSimulateableAction('a.b'),
                'bad' => new StubSimulateableAction('bad', ActionResult::failure('boom')),
                'data.find_orders' => new StubRecordsAction([['entity_id' => 1]]),
            ]
        );
        $byKey = $this->byKey($result['steps']);
        $this->assertStringContainsString('1 ', $byKey['after']->getConfig()['n']);
        $this->assertStringContainsString('boom', $byKey['after']->getConfig()['n']);
        $this->assertSame(TraceStepStatus::WOULD_FAIL, $byKey['bad']->getStatus());
        $this->assertSame(TraceStepStatus::WOULD_RUN, $byKey['after']->getStatus());
    }

    public function testWalkToFillsInTheWayToAStepWhateverTheConditionsSay(): void
    {
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'check', 'steps' => [
            'check' => ['type' => 'branch', 'conditions_serialized' => '{"never":1}', 'on_true' => 'coupon', 'on_false' => null],
            'coupon' => ['type' => 'action', 'action' => 'coupon', 'next' => 'orders'],
            'orders' => ['type' => 'action', 'action' => 'orders', 'next' => 'loop'],
            'loop' => ['type' => 'foreach', 'list' => 'steps.orders.items', 'body' => 'inside', 'next' => 'after'],
            'inside' => ['type' => 'action', 'action' => 'coupon', 'next' => 'mail'],
            'mail' => ['type' => 'action', 'action' => 'mail'],
            'after' => ['type' => 'action', 'action' => 'coupon'],
        ]]);
        $walker = $this->walker([
            'coupon' => new StubSimulateableAction('coupon', ActionResult::success(['code' => 'SAVE10'])),
            'orders' => new StubRecordsAction([['increment_id' => '7'], ['increment_id' => '8']]),
            'mail' => new StubSimulateableAction('mail'),
        ], new StubConditionEvaluator(['{"never":1}' => false]));
        $ctx = new ExecutionContext(new WorkflowExecutionStub('dry-run', 1, 0));

        $walker->walkTo('mail', $definition, $ctx, 'sales_order');

        $this->assertSame('SAVE10', $ctx->resolvePath('steps.coupon.code'));
        $this->assertSame('SAVE10', $ctx->resolvePath('steps.inside.code'));
        $this->assertSame('7', $ctx->resolvePath('item.increment_id'));
        $this->assertSame(null, $ctx->resolvePath('steps.after'));
    }
}
