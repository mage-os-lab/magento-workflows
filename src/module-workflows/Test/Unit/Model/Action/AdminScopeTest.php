<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Action;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use PHPUnit\Framework\TestCase;

class AdminScopeTest extends TestCase
{
    public function testTheChangeRunsForAllStoreViewsAndTheStoreViewComesBack(): void
    {
        $stores = $this->stores();
        $scope = new AdminScope($stores, new EntityCacheCleaner());

        $seen = $scope->run(static fn (): int => $stores->current);

        $this->assertSame(0, $seen);
        $this->assertSame(1, $stores->current);
        $this->assertSame(2, $scope->run(static fn (): int => $stores->current, 2));
    }

    public function testTheStoreViewComesBackAfterAnError(): void
    {
        $stores = $this->stores();
        try {
            (new AdminScope($stores, new EntityCacheCleaner()))->run(static fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException $e) {
            unset($e);
        }

        $this->assertSame(1, $stores->current);
    }

    private function stores(): object
    {
        return new class extends StubStoreManager {
            public int $current = 1;

            public function getStore($storeId = null)
            {
                return new DataObject(['id' => $this->current]);
            }

            public function setCurrentStore($store)
            {
                $this->current = (int)$store;
            }
        };
    }
}
