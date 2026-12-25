<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Model;

use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory;
use MageOS\WorkflowsCustomer\Model\OpenCarts;
use PHPUnit\Framework\TestCase;

class OpenCartsTest extends TestCase
{
    public function testDeletesOnlyTheCustomersOpenCarts(): void
    {
        $cart = new class {
            public int $deleted = 0;

            public function delete(): void
            {
                $this->deleted++;
            }
        };
        $collection = new class ($cart) {
            public array $filters = [];

            public function __construct(private readonly object $cart)
            {
            }

            public function addFieldToFilter(string $field, $condition): self
            {
                $this->filters[$field] = $condition;
                return $this;
            }

            public function getItems(): array
            {
                return [$this->cart];
            }
        };
        $factory = new class ($collection) extends CollectionFactory {
            public function __construct(private readonly object $collection)
            {
            }

            public function create(array $data = [])
            {
                return $this->collection;
            }
        };

        (new OpenCarts($factory))->delete(7);

        // Magento keeps ordered carts as inactive ones; payment providers may still ask for them
        $this->assertSame(['customer_id' => ['eq' => 7], 'is_active' => ['eq' => 1]], $collection->filters);
        $this->assertSame(1, $cart->deleted);
    }
}
