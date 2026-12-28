<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit\Model;

use MageOS\WorkflowsTriggersCore\Model\EventSample;
use PHPUnit\Framework\TestCase;

class EventSampleTest extends TestCase
{
    public function testThereMustBeAnExistingRecord(): void
    {
        foreach ([[], ['entity_id' => '6 more'], ['entity_id' => 0], ['entity_id' => 7, 'is_deleted' => 1]] as $data) {
            self::assertNull(EventSample::read($data));
        }
    }

    public function testCustomersAndProductsAreIdentifiedByTheirOwnField(): void
    {
        self::assertSame(['record' => 9, 'values' => []], EventSample::read(['id' => 9, 'email' => 'x@example.org']));
        self::assertSame(['record' => 4, 'values' => []], EventSample::read(['id' => 9, 'entity_id' => 4]));
        self::assertNull(EventSample::read(['id' => 9, 'entity_id' => 0]));
    }

    public function testOnlyTypedBusinessInputsSurvive(): void
    {
        self::assertSame([
            'record' => 12,
            'values' => ['discount_amount' => '-15.00', 'is_active' => '0', 'invoice.grand_total' => '12.5',
                'from_status' => 'custom_1'],
        ], EventSample::read([
            'entity_id' => '12', 'store_id' => 2, 'customer_id' => 7, 'password' => 'private',
            'from_status' => 'custom_1', 'to_status' => 'personal information', 'status' => ['untrusted'],
            'discount_amount' => '-15.00', 'is_active' => false, 'invoice' => ['grand_total' => 12.5, 'email' => 'x'],
            'grand_total' => 'x@example.org', 'price' => 'not-a-number', 'comment' => 'more',
        ]));
    }
}
