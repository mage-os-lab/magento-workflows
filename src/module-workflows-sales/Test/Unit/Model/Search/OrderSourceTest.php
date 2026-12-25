<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Model\Search;

use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\WorkflowsSales\Model\Search\CartSource;
use MageOS\WorkflowsSales\Model\Search\OrderSource;
use MageOS\WorkflowsSales\Model\Search\SalesOptions;
use PHPUnit\Framework\TestCase;

class OrderSourceTest extends TestCase
{
    /**
     * A variable often only has the ID of a record
     */
    public function testRecordsCanBeFoundByTheirId(): void
    {
        $options = (new \ReflectionClass(SalesOptions::class))->newInstanceWithoutConstructor();
        foreach ([new OrderSource($options, new RecordingResourceConnection()), new CartSource($options)] as $source) {
            $field = $source->getFields()['entity_id'];
            $this->assertSame('main.entity_id', $field->column);
            $this->assertTrue(in_array('==', $field->getOperators(), true));
        }
    }

    public function testNamesTheProductsOfEachOrder(): void
    {
        $resource = new RecordingResourceConnection();
        $resource->answers = [[
            ['order_id' => '7', 'name' => 'Bag', 'qty_ordered' => '2.0000'],
            ['order_id' => '7', 'name' => 'Rope', 'qty_ordered' => '1.5000'],
            ...array_fill(0, 23, ['order_id' => '9', 'name' => 'Cup', 'qty_ordered' => '1.0000']),
        ]];
        $options = (new \ReflectionClass(SalesOptions::class))->newInstanceWithoutConstructor();
        $orders = (new OrderSource($options, $resource))->complete([7 => [], 8 => [], 9 => []]);

        $this->assertSame('2 × Bag, 1.5 × Rope', $orders[7]['products']);
        $this->assertSame('', $orders[8]['products']);
        $this->assertSame(str_repeat('1 × Cup, ', 19) . '1 × Cup and 3 more', $orders[9]['products']);
    }
}
