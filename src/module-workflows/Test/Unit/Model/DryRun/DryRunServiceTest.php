<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\DryRun;

use Magento\Framework\DataObject;
use MageOS\Workflows\Api\ChecksStartInterface;
use MageOS\Workflows\Api\EntityLookupInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\DryRun\FanOutTracePreview;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\Workflows\Model\DryRun\Trace;
use MageOS\Workflows\Model\DryRun\TraceStepStatus;
use MageOS\Workflows\Model\DryRun\Walker;
use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Engine\WebsiteScope;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\Workflows\Model\Relation\RelationContext;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Validation\Check\ActionCodesCheck;
use MageOS\Workflows\Model\Validation\Check\ConditionsShapeCheck;
use MageOS\Workflows\Model\Validation\Check\GraphCheck;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubConditionEvaluator;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubSecretReferences;
use MageOS\Workflows\Test\Unit\Stub\StubSimulateableAction;
use MageOS\Workflows\Test\Unit\Stub\StubSimulationContextFactory;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * DryRunService orchestration: the validation subset short-circuit, the
 * missing-entity trace-level error, the root-condition skip, and the happy path
 * that produces a walked trace.
 */
class DryRunServiceTest extends TestCase
{
    private bool $maySecrets = true;

    /** @var array<string, EntityLookupInterface> */
    private array $lookups = [];

    private StubConditionEvaluator $evaluator;

    /**
     * @param array<string, \MageOS\Workflows\Api\ActionInterface> $actions
     * @param array<string, bool> $conditionResults
     * @param array<string, DataObject> $entities
     * @param array<string, \MageOS\Workflows\Api\TriggerRecordsInterface> $sources
     */
    private function service(
        array $actions = [],
        array $conditionResults = [],
        array $entities = [],
        array $sources = []
    ): DryRunService {
        $pool = new ActionPool($actions);
        $validator = new WorkflowValidator(new StepNames($pool, new StubTriggerRegistry()), [
            new StructuralCheck(),
            new GraphCheck(),
            new ActionCodesCheck($pool),
            new ConditionsShapeCheck(),
        ]);
        $walker = new Walker(
            new StubConditionEvaluator($conditionResults),
            new StubHydrationProvider($entities),
            new StubVariableResolver(),
            $pool,
            new DelayCalculator(),
            new StubScopeConfig(['general/locale/timezone' => 'UTC']),
            new LoopItems(new StubScopeConfig()),
            new StubTriggerRegistry(),
            new SimulatedChanges(),
            new StubTimezone(),
            new StubRecordAccess(),
            new SecretMask()
        );
        return new DryRunService(
            $validator,
            $this->evaluator = new StubConditionEvaluator($conditionResults),
            new StubHydrationProvider($entities),
            $walker,
            new StubSimulationContextFactory(),
            new FanOutTracePreview(
                new RelationPool([]),
                new RelationContext(
                    new RelationPool([]),
                    new StubStoreManager(),
                    new StubScopeConfig([]),
                    new NullLogger()
                ),
                new StubHydrationProvider($entities),
                new StubScopeConfig([])
            ),
            new VariableCatalog(
                new StubTriggerRegistry(),
                new TriggerPayload(new StubTriggerRegistry(), new StubHydrationProvider($entities), new StubRecordAccess()),
                $pool,
                new LoopItems(new StubScopeConfig()),
                new ReadableValue(new ActionPool()),
                new ShopFormats(new StubTimezone(), new StubScopeConfig(), new StubStores()),
                new RecordUrls(new StubBackendUrl())
            ),
            new StubRecordAccess(),
            new WebsiteScope(new StubStoreManager()),
            new class ($this->maySecrets) extends WorkflowLifecycle {
                public function __construct(private readonly bool $maySecrets)
                {
                }

                public function assertMayTest(array $fields, int $workflowId): void
                {
                    (new StubSecretReferences($this->maySecrets))->assertMayChange($fields);
                }
            },
            new TriggerRecordsPool(
                new EntityLookupPool(new StubRecordAccess(), $this->lookups),
                new StubRecordAccess(),
                $sources
            ),
            new SimulatedChanges()
        );
    }

    public function testOnlyWhoMayTestsConditionsWithAStoredKey(): void
    {
        $definition = '{"schema":1,"entry":"s1","steps":{"s1":{"type":"action","action":"a.b","next":null}}}';
        $conditions = '{"value":"{{ secrets.api }}"}';
        $request = new DryRunRequest($definition, $conditions, 'sales_order', null, ['entity_id' => 1]);
        $actions = ['a.b' => new StubSimulateableAction('a.b')];
        $this->assertFalse($this->service($actions)->run($request)->hasErrors());

        $this->maySecrets = false;
        $trace = $this->service($actions)->run($request);
        $this->assertStringContainsString('uses a stored key', $trace->getValidation()[0]->getMessage());
        $this->assertCount(0, $trace->getSteps());
    }

    /**
     * Which record fits would tell what the key is
     */
    public function testRecordsAreOnlyComparedWithAStoredKeyForWhoMayUseIt(): void
    {
        $this->lookups = ['sales_order' => new class implements EntityLookupInterface {
            public function search(string $query, int $limit): array
            {
                return [['id' => 2, 'label' => 'B'], ['id' => 1, 'label' => 'A']];
            }

            public function findIds(string $query, int $limit): array
            {
                return [];
            }

            public function getLabels(array $ids): array
            {
                return [];
            }
        }];
        $request = new DryRunRequest('{"steps":{}}', '{"value":"{{ secrets.api }}"}', 'sales_order');

        $service = $this->service();
        $this->assertSame([2, 1], array_column($service->getRecords($request), 'id'));
        $this->assertCount(1, $this->evaluator->calls);

        $this->maySecrets = false;
        $service = $this->service();
        $this->assertSame([2, 1], array_column($service->getRecords($request), 'id'));
        $this->assertCount(0, $this->evaluator->calls);
    }

    public function testBrokenGraphReturnsFindingsAndNoTrace(): void
    {
        // A cycle reachable from entry is a graph error: no trace is fabricated.
        $definition = json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'a.b', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'a.b', 'next' => 's1'],
            ],
        ]);
        $trace = $this->service(['a.b' => new StubSimulateableAction('a.b')])
            ->run(new DryRunRequest((string) $definition, null, 'sales_order', 1));

        $this->assertTrue($trace->hasErrors());
        $this->assertCount(0, $trace->getSteps());
    }

    public function testMissingEntityIsATraceLevelError(): void
    {
        $definition = json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]],
        ]);
        // No entity registered => entity 999 is missing.
        $trace = $this->service(['a.b' => new StubSimulateableAction('a.b')])
            ->run(new DryRunRequest((string) $definition, null, 'sales_order', 999));

        $this->assertTrue($trace->hasErrors());
        $this->assertSame('DRY_RUN_ENTITY_NOT_FOUND', $trace->getValidation()[0]->getCode());
        $this->assertCount(0, $trace->getSteps());
    }

    public function testRootConditionsNotMatchingYieldsSkippedTrace(): void
    {
        $definition = json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]],
        ]);
        $trace = $this->service(
            ['a.b' => new StubSimulateableAction('a.b')],
            ['{"root":1}' => false],
            ['sales_order:1' => new DataObject(['entity_id' => 1])]
        )->run(new DryRunRequest((string) $definition, '{"root":1}', 'sales_order', 1));

        $this->assertTrue($trace->isSkipped());
        $this->assertCount(0, $trace->getSteps());
    }

    public function testHappyPathProducesWalkedTrace(): void
    {
        $definition = json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'order.add_comment', 'next' => 's2'],
                's2' => ['type' => 'stop'],
            ],
        ]);
        $trace = $this->service(
            ['order.add_comment' => new StubSimulateableAction('order.add_comment')],
            [],
            ['sales_order:1' => new DataObject(['entity_id' => 1])]
        )->run(new DryRunRequest((string) $definition, null, 'sales_order', 1, null, 7, 'My workflow'));

        $this->assertFalse($trace->hasErrors());
        $this->assertFalse($trace->isSkipped());
        $this->assertCount(2, $trace->getSteps());
        $this->assertSame(TraceStepStatus::WOULD_RUN, $trace->getSteps()[0]->getStatus());
        $this->assertSame(7, $trace->getWorkflow()['id']);
    }

    public function testSaysThatTheStartWouldNotHappenWithThisRecord(): void
    {
        $source = new class implements ChecksStartInterface {
            public function getRecordType(): string
            {
                return 'quote';
            }

            public function search(string $query, int $limit): array
            {
                return [];
            }

            public function getObstacle(int $entityId): ?string
            {
                return $entityId === 1 ? 'This cart was already ordered.' : null;
            }
        };
        $service = $this->service(
            ['a.b' => new StubSimulateableAction('a.b')],
            [],
            ['quote:1' => new DataObject(['entity_id' => 1]), 'quote:2' => new DataObject(['entity_id' => 2])],
            ['quote.abandoned' => $source]
        );
        $definition = (string) json_encode(
            ['schema' => 1, 'entry' => 's1', 'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]]]
        );
        $test = static fn (int $id): Trace => $service->run(
            new DryRunRequest($definition, null, 'quote', $id, null, 7, '', null, 'event', 'quote.abandoned')
        );

        $this->assertSame('This cart was already ordered.', $test(1)->getObstacle());
        $this->assertCount(1, $test(1)->getSteps(), 'The steps can still be looked at');
        $this->assertNull($test(2)->getObstacle());
    }

    public function testSyntheticPayloadSkipsEntityLookup(): void
    {
        $definition = json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]],
        ]);
        // No entity registered, but a synthetic payload bypasses hydration.
        $trace = $this->service(['a.b' => new StubSimulateableAction('a.b')])
            ->run(new DryRunRequest((string) $definition, null, 'sales_order', null, ['entity_id' => 0, 'grand_total' => '500']));

        $this->assertFalse($trace->hasErrors());
        $this->assertCount(1, $trace->getSteps());
    }

    public function testARecordOfAnotherWebsiteSaysSo(): void
    {
        $definition = (string) json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null]],
        ]);
        $run = fn (array $websiteIds): Trace => $this->service(
            ['a.b' => new StubSimulateableAction('a.b')],
            [],
            ['sales_order:1' => new DataObject(['entity_id' => 1, 'store_id' => 3])]
        )->run(new DryRunRequest(
            $definition,
            null,
            'sales_order',
            1,
            null,
            7,
            'My workflow',
            null,
            '',
            '',
            ['store_id' => 3],
            $websiteIds
        ));

        $this->assertSame('DRY_RUN_OTHER_WEBSITE', $run([2])->getValidation()[0]->getCode());
        $this->assertCount(0, $run([2])->getSteps());
        $this->assertCount(1, $run([1, 2])->getSteps());
        $this->assertCount(1, $run([])->getSteps());
    }

    public function testAListOfTestValuesReplacesTheWholeList(): void
    {
        $definition = (string) json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => ['s1' => ['type' => 'action', 'action' => 'a.b', 'next' => null, 'config' => [
                'text' => '{{ trigger.items.0.sku }}|{{ trigger.items.1.sku }}|{{ trigger.address.city }}|'
                    . '{{ trigger.address.street }}',
            ]]],
        ]);
        $trace = $this->service(['a.b' => new StubSimulateableAction('a.b')])->run(new DryRunRequest(
            $definition,
            null,
            'sales_order',
            null,
            [
                'items' => [['sku' => 'A'], ['sku' => 'B']],
                'address' => ['city' => 'Rome', 'street' => 'Via Appia'],
            ],
            null,
            '',
            null,
            '',
            '',
            ['items' => [['sku' => 'C']], 'address' => ['city' => 'Milan']]
        ));

        $this->assertSame('C||Milan|Via Appia', $trace->getSteps()[0]->toArray()['config']['text']);
    }
}
