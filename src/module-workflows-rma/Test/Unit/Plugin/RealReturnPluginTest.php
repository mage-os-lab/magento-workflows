<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Plugin;

use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\WorkflowsRma\Model\ReturnPayload;
use MageOS\WorkflowsRma\Plugin\RealReturnPlugin;
use PHPUnit\Framework\TestCase;

class RealReturnPluginTest extends TestCase
{
    private const EXAMPLE = ['entity_id' => 7, 'return' => ['entity_id' => '12']];

    /**
     * @return array<string, mixed>
     */
    private function get(string $event, int $orderId, bool $isAllowed = true): array
    {
        $payload = new class () extends ReturnPayload {
            public function __construct()
            {
            }

            public function getNewestId(int $orderId): ?int
            {
                return $orderId === 7 ? 81 : null;
            }

            public function build(int $returnId): ?array
            {
                return ['entity_id' => $returnId, 'reason_code' => 'defective'];
            }
        };
        $access = new class ($isAllowed) extends RecordAccess {
            public function __construct(private readonly bool $isAllowed)
            {
            }

            public function isAllowed(string $entityType): bool
            {
                return $this->isAllowed;
            }
        };
        return (new RealReturnPlugin($payload, $access))->afterGetSamplePayload(
            (new \ReflectionClass(VariableCatalog::class))->newInstanceWithoutConstructor(),
            self::EXAMPLE,
            'event',
            $event,
            'sales_order',
            $orderId
        );
    }

    public function testUsesTheReturnOfTheOrder(): void
    {
        $data = $this->get('sales.return.approved', 7);

        $this->assertSame(81, $data['return']['entity_id']);
        $this->assertSame(7, $data['entity_id']);
    }

    public function testKeepsTheExampleOtherwise(): void
    {
        $this->assertSame(self::EXAMPLE, $this->get('sales.return.approved', 8), 'No return');
        $this->assertSame(self::EXAMPLE, $this->get('sales.return.approved', 0), 'No order');
        $this->assertSame(self::EXAMPLE, $this->get('sales.order.created', 7), 'Another trigger');
        $this->assertSame(self::EXAMPLE, $this->get('sales.return.approved', 7, false), 'No permission');
    }
}
