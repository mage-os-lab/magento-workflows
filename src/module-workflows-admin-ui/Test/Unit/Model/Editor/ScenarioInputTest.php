<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Editor;

use MageOS\WorkflowsAdminUi\Model\Editor\ScenarioInput;
use PHPUnit\Framework\TestCase;

class ScenarioInputTest extends TestCase
{
    private const EXAMPLE = [
        'name' => 'At the threshold',
        'record' => 17,
        'values' => ['previous_status' => 'processing', 'shipment.qty' => '3'],
        'cases' => [
            'labels' => ['grand_total' => 'Total'],
            'match' => ['grand_total' => '500.01'],
            'miss' => ['grand_total' => '500'],
        ],
    ];

    public function testKeepOnlyTheNameRecordNumberAndExplicitInputs(): void
    {
        $sent = self::EXAMPLE + ['payload' => ['email' => 'example@example.com'], 'history' => 'ignored'];
        self::assertSame(self::EXAMPLE, ScenarioInput::read($sent));
        self::assertSame(
            ['name' => 'With an order', 'record' => 1, 'values' => [], 'cases' => null],
            ScenarioInput::read(['name' => ' With an order ', 'record' => 1])
        );
    }

    public function testRefuseAmbiguousPathsCredentialsIdentitiesAndUnboundedInputs(): void
    {
        foreach ([
            ['name' => ' '], ['name' => str_repeat('a', 81)], ['record' => 0], ['record' => 11.5],
            ['values' => 'not fields'], ['values' => ['a' => ['b' => 1]]],
            ['values' => ['a' => str_repeat('a', 513)]],
            ['cases' => ['labels' => ['total' => 'Price'], 'match' => ['total' => '1'], 'miss' => []]],
            ['cases' => ['labels' => ['a' => 'a'], 'match' => ['a' => '1'], 'miss' => ['b' => '2']]],
        ] as $invalid) {
            self::assertNull(ScenarioInput::read($invalid + self::EXAMPLE));
        }
        foreach ([
            'store_id', 'customer_id', 'a.entity_id', 'payment.cc_cid_enc', 'giftcard_code',
            'foo.__proto__.bar', 'constructor.prototype.key', 'api_key', 'token', 'secret', 'a..b',
        ] as $field) {
            self::assertNull(ScenarioInput::read(['values' => [$field => '1']] + self::EXAMPLE));
        }
    }
}
