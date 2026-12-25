<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Engine;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\FreshData;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSearch;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class FreshDataTest extends TestCase
{
    private const OLD = [
        ['entity_id' => 1, 'status' => 'old'],
        ['entity_id' => 2, 'status' => 'old'],
        ['entity_id' => 3, 'status' => 'old'],
    ];

    public function testFoundRecordsAreLoadedAgain(): void
    {
        $this->assertSame(
            [['entity_id' => 1, 'status' => 'new'], ['entity_id' => 3, 'status' => 'new']],
            $this->load(['entity_id' => 7], ['find' => ['items' => self::OLD]])->getSteps()['find']['items'],
            'The second one was deleted'
        );
    }

    public function testInsideALoopTheItemsBeforeKeepTheirPlaces(): void
    {
        $items = $this->load(['entity_id' => 7], ['find' => ['items' => self::OLD]], 'steps.find.items', 2)
            ->getSteps()['find']['items'];

        $this->assertSame(['old', 'old', 'new'], array_column($items, 'status'), 'So the third one is still next');
    }

    public function testALoopGoesOnWithTheSameItemsOfTheOrder(): void
    {
        $trigger = ['entity_id' => 7, 'status' => 'old', 'items' => ['a', 'b', 'c']];

        $this->assertEquals(
            ['entity_id' => 7, 'status' => 'new', 'items' => ['a', 'b', 'c']],
            $this->load($trigger, [], 'trigger.items', 1)->getTrigger()
        );
        $this->assertSame(['x'], $this->load($trigger, [])->getTrigger()['items']);
    }

    public function testADigestCountsOnlyTheRecordsThatStillExist(): void
    {
        $trigger = ['batch' => true, 'count' => 12, 'items' => [
            ['entity_id' => 7, 'status' => 'old'],
            ['entity_id' => 8, 'status' => 'old'],
        ]];

        $this->assertEquals(
            ['batch' => true, 'count' => 11, 'items' => [['entity_id' => 7, 'status' => 'new']]],
            $this->load($trigger, [])->getTrigger()
        );
    }

    /**
     * @param array<string, mixed> $trigger
     * @param array<string, array<string, mixed>> $steps
     */
    private function load(array $trigger, array $steps, string $list = '', int $started = 0): ExecutionContext
    {
        $ctx = new ExecutionContext(new WorkflowExecutionStub('uuid', 7), $trigger, $steps);
        $fresh = new FreshData(
            new TriggerPayload(
                new StubTriggerRegistry(),
                new StubHydrationProvider(['sales_order:7' => new DataObject(['status' => 'new', 'items' => ['x']])]),
                new StubRecordAccess()
            ),
            new ActionPool(['orders' => new FindRecords(new StubRecordSearch([
                ['entity_id' => 1, 'status' => 'new'],
                ['entity_id' => 3, 'status' => 'new'],
            ]), new StubRecordSource(), 'orders')]),
            new EntityCacheCleaner()
        );
        $fresh->load($ctx, Definition::fromArray(['schema' => 5, 'entry' => 'find', 'steps' => [
            'find' => ['type' => 'action', 'action' => 'orders', 'next' => null],
        ]]), 'sales_order', null, $list, $started);

        return $ctx;
    }
}
