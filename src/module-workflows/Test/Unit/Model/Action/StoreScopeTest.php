<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Action;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class StoreScopeTest extends TestCase
{
    public function testWithoutAChoiceTheStoreViewOfTheRunCounts(): void
    {
        $this->assertSame(2, $this->resolve([]));
        $this->assertSame(2, $this->resolve(['store_id' => '']));
        $this->assertSame(2, $this->resolve(['store_id' => 'event']));
    }

    public function testAShopWithOneStoreViewKeepsItsValuesForAll(): void
    {
        $this->assertSame(0, (new StoreScope(new StubStores(single: true)))->resolve([], $this->ctx()));
    }

    public function testOnlyOneOfSeveralStoreViewsHasValuesOfItsOwn(): void
    {
        $scope = new StoreScope(new StubStores());
        $this->assertTrue($scope->hasOwnValues(1));
        $this->assertFalse($scope->hasOwnValues(0));
        $this->assertFalse((new StoreScope(new StubStores(single: true)))->hasOwnValues(1));
    }

    public function testAnActionCanDefaultToAllStoreViews(): void
    {
        $scope = new StoreScope(new StubStores());

        $this->assertSame(0, $scope->resolve([], $this->ctx(), '0'));
        $this->assertSame('0', $scope->getField('0')['default']);
    }

    public function testAChosenStoreViewWins(): void
    {
        $this->assertSame(0, $this->resolve(['store_id' => '0']));
        $this->assertSame(1, $this->resolve(['store_id' => '1']));
    }

    public function testADeletedStoreViewFailsInsteadOfChangingAnotherOne(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no longer exists');
        $this->resolve(['store_id' => '9']);
    }

    public function testTheFieldOffersEveryStoreView(): void
    {
        $options = (new StoreScope(new StubStores()))->getField()['options'];

        $this->assertSame(['event', '0', '1', '2'], array_column($options, 'value'));
        $this->assertSame('German', $options[3]['label']);
    }

    private function resolve(array $config): int
    {
        return (new StoreScope(new StubStores()))->resolve($config, $this->ctx());
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 1, storeId: 2));
    }
}
