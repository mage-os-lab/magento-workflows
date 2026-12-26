<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Test\Unit\Model;

use MageOS\WorkflowsWebhook\Model\Message;
use PHPUnit\Framework\TestCase;

class MessageTest extends TestCase
{
    private const DATA = [
        'workflow_id' => 3,
        'store' => 'default',
        'connection' => 'Warehouse',
        'reference' => 'Parcel 7021',
    ];

    public function testOnlyDeclaredFieldsCanReachTheWorkflow(): void
    {
        $message = Message::read(json_encode(['type' => 'delivery.ready', 'data' => self::DATA + [
            'message' => 'Arrived',
            'store_id' => 83,
            'entity_id' => 52,
            'event_id' => 'other',
            'customer' => ['name' => 'Example'],
        ]], JSON_THROW_ON_ERROR));
        self::assertNotNull($message);
        self::assertSame(3, $message->workflowId);
        self::assertSame('default', $message->storeCode);
        self::assertSame('Warehouse', $message->connection);
        self::assertSame([
            'store_id' => 7,
            'event_id' => 'webhook:Warehouse:msg_123',
            'delivery_id' => 'msg_123',
            'event_type' => 'delivery.ready',
            'reference' => 'Parcel 7021',
            'status' => '',
            'message' => 'Arrived',
        ], $message->fields(7, 'msg_123'));
    }

    public function testMalformedInputIsRejectedWithoutReadingTheDestination(): void
    {
        foreach (['', 'invalid', '[]', 'null', 'true', '1', '{}', '"text"', '{"type":"ok","data":false}'] as $body) {
            self::assertNull(Message::read($body));
        }
        foreach ([
            ['workflow_id' => true],
            ['workflow_id' => 0],
            ['workflow_id' => 4294967296],
            ['store' => []],
            ['store' => '2'],
            ['connection' => '*'],
            ['connection' => ''],
            ['connection' => str_repeat('k', 129)],
            ['reference' => ' '],
            ['reference' => false],
            ['status' => []],
            ['message' => "Two\nlines"],
            ['message' => str_repeat('m', 1001)],
            ['other' => str_repeat('a', Message::MAX_BYTES)],
        ] as $invalid) {
            self::assertNull(Message::read(json_encode([
                'type' => 'delivery.ready',
                'data' => $invalid + self::DATA,
            ], JSON_THROW_ON_ERROR)));
        }
    }
}
