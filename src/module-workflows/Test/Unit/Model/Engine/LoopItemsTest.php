<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Engine;

use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class LoopItemsTest extends TestCase
{
    private const PRODUCT = 'catalog_product';

    public function testWithoutALoopTheRecordIsTheOneOfTheWorkflow(): void
    {
        $this->assertSame(42, $this->find(self::PRODUCT));
        $this->assertNull($this->find('sales_order'));
    }

    public function testInALoopTheItemComesFirst(): void
    {
        $found = ['record_type' => self::PRODUCT, 'entity_id' => '7'];

        $this->assertSame(7, $this->find(self::PRODUCT, $found));
        $this->assertSame(7, $this->find('sales_order', $found));
        $this->assertSame(8, $this->find('sales_order', ['product_id' => 8, 'sku' => 'a']));
    }

    public function testAMemberOrAddressNamesItsCompany(): void
    {
        $member = ['record_type' => 'company_member', 'entity_id' => '14', 'company_id' => '3'];

        $items = new LoopItems(new StubScopeConfig());
        $this->assertSame(3, $items->getRecordId(['company'], $member, 'none'));
        $this->assertSame(['company_member', 'company'], $items->getRecordTypes($member));
    }

    public function testAnotherKindOfItemLeavesTheRecordOfTheWorkflow(): void
    {
        $this->assertSame(42, $this->find(self::PRODUCT, 'red'));
        $this->assertNull($this->find('sales_order', 'red'));
        $this->assertNull($this->find('sales_order', ['record_type' => 'customer', 'entity_id' => 7]));
    }

    public function testAnItemWithoutItsProductIsNeverReplacedByAnotherOne(): void
    {
        $this->expectException(MissingRecordException::class);
        $this->find(self::PRODUCT, ['product_id' => null]);
    }

    private function find(string $workflowEntity, mixed $item = null): ?int
    {
        $ctx = new ExecutionContext(
            new WorkflowExecutionStub(entityId: 42),
            [],
            [],
            ['entity_type' => $workflowEntity]
        );
        if ($item !== null) {
            $ctx->enterItem(0, $item);
        }
        return (new LoopItems(new StubScopeConfig()))->findRecordId(self::PRODUCT, $ctx);
    }
}
