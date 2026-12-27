<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Action;

use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\TagNames;
use MageOS\Tags\Model\TagWriter;
use MageOS\Tags\Test\Unit\Stub\FakeConnection;
use MageOS\Tags\Test\Unit\Stub\FakeEventManager;
use MageOS\Tags\Test\Unit\Stub\FakeTag;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTags\Action\ChangeTags;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class ChangeTagsTest extends TestCase
{
    private FakeTag $tag;
    private TagWriter $writer;
    private int|string $foundInDatabase = 0;
    private SimulatedChanges $simulatedChanges;

    public function setUp(): void
    {
        $this->tag = new FakeTag();
        $this->simulatedChanges = new SimulatedChanges();
        $this->writer = new TagWriter(new FakeConnection($this->tag, [7, 9]), $this->tag, new FakeEventManager());
    }

    public function testAddsAndRemovesTags(): void
    {
        $added = $this->change('order', 'VIP, Gift wrap,,vip');
        $this->assertTrue($added->isSuccess());
        $this->assertSame('VIP, Gift wrap', $added->getOutput()['tags']);
        // A message in the next step can list the tags, even if this one had nothing to do
        $again = $this->change('order', 'vip');
        $this->assertSame(['skipped', 'VIP, Gift wrap'], [$again->getStatus(), $again->getOutput()['tags']]);

        $this->assertSame('Gift wrap', $this->change('order', 'vip, unknown', true)->getOutput()['tags']);
        $this->assertSame('skipped', $this->change('order', 'vip', true)->getStatus());
    }

    public function testATestRunChangesNothing(): void
    {
        $this->change('product', 'VIP', false, 'catalog_product');
        $this->foundInDatabase = '24-MB05';
        $added = $this->action('product', false)->simulate($this->ctx('catalog_product'), ['tags' => 'vip, New']);
        $this->assertSame('Add the tags to product 24-MB05: New', $added->getOutput()['would']);
        $this->assertSame('VIP, New', $added->getOutput()['tags']);

        $removed = $this->action('product', true)->simulate($this->ctx('catalog_product'), ['tags' => 'vip, New']);
        $this->assertSame('Remove the tags from product 24-MB05: VIP', $removed->getOutput()['would']);
        $again = $this->action('product', false)->simulate($this->ctx('catalog_product'), ['tags' => 'vip']);
        $this->assertSame(['skipped', 'VIP'], [$again->getStatus(), $again->getOutput()['tags']]);
        $this->assertSame('These tags were already there (product 24-MB05)', $again->getOutput()['reason']);
        $this->assertSame('', $removed->getOutput()['tags']);
        $this->assertSame([1 => 'VIP'], $this->tag->getOfRecords(RecordType::Product, [7])[7]);
    }

    public function testATestTakesItsEarlierStepsIntoAccount(): void
    {
        $ctx = $this->ctx('catalog_product');
        $this->simulatedChanges->enter($ctx, 'add', []);
        $this->action('product', false)->simulate($ctx, ['tags' => 'sold out']);

        $this->simulatedChanges->enter($ctx, 'remove', ['add']);
        $removed = $this->action('product', true)->simulate($ctx, ['tags' => 'Sold out']);
        $this->assertSame('Remove the tags from product 0: sold out', $removed->getOutput()['would']);

        // On a path that never comes past the first step the tag isn't there
        $this->simulatedChanges->enter($ctx, 'other', []);
        $this->assertSame('skipped', $this->action('product', true)
            ->simulate($ctx, ['tags' => 'sold out'])->getStatus());
    }

    public function testSaysWhatIsWrong(): void
    {
        foreach (['', ' , ', str_repeat('x', 61)] as $tags) {
            $result = $this->change('order', $tags);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
        }
    }

    public function testSaysThatTheOrderIsGone(): void
    {
        $this->expectException(MissingRecordException::class);
        $this->expectExceptionMessage('There\'s no order with the ID 8.');
        $this->action('order', false)->execute($this->ctx('sales_order', 8), ['tags' => 'x']);
    }

    public function testTagsTheCustomerOfAnOrder(): void
    {
        $this->foundInDatabase = 9;
        $this->assertTrue($this->change('customer', 'Repeat buyer')->isSuccess());
        $this->assertSame([9], array_keys($this->tag->links));

        $this->foundInDatabase = 0;
        $guest = $this->change('customer', 'Repeat buyer');
        $this->assertSame('skipped', $guest->getStatus());
    }

    public function testInALoopTheItemIsTagged(): void
    {
        $ctx = $this->ctx('sales_order');
        $ctx->enterItem(0, ['record_type' => 'sales_order', 'entity_id' => 5, 'customer_id' => 9]);
        // What the executor does before it calls an action
        $ctx->setItemEntityId(9);
        $this->foundInDatabase = 7;

        $this->assertTrue($this->action('customer', false)->execute($ctx, ['tags' => 'x'])->isSuccess());
        $this->assertSame([9], array_keys($this->tag->links));
    }

    private function change(
        string $type,
        string $tags,
        bool $isRemoval = false,
        string $entity = 'sales_order'
    ): ActionResultInterface {
        return $this->action($type, $isRemoval)->execute($this->ctx($entity), ['tags' => $tags]);
    }

    private function action(string $type, bool $isRemoval): ChangeTags
    {
        $connection = new class ($this->foundInDatabase) {
            public function __construct(private readonly int|string $value)
            {
            }

            public function __call(string $method, array $arguments): self
            {
                return $this;
            }

            public function fetchOne(): string
            {
                return (string) $this->value;
            }
        };
        return new ChangeTags(
            $this->writer,
            new TagNames(),
            $this->tag,
            new LoopItems(new StubScopeConfig()),
            new FakeResourceConnection($connection),
            $this->simulatedChanges,
            $type,
            $isRemoval
        );
    }

    private function ctx(string $entity, int $entityId = 7): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: $entityId), [], [], ['entity_type' => $entity]);
    }
}
