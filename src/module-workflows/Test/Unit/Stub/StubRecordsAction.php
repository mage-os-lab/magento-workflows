<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * A "Get orders" that returns the given orders
 */
class StubRecordsAction implements ActionInterface, SimulateableActionInterface, ReturnsRecordsInterface
{
    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function __construct(private readonly array $items = [])
    {
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return ActionResult::success(['items' => $this->items, 'count' => count($this->items)]);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->execute($ctx, $config);
    }

    public function getOutputFields(): array
    {
        return ['items' => 'Orders found', 'count' => 'Number of orders'];
    }

    public function getRecordType(): string
    {
        return 'sales_order';
    }

    public function getRecordFields(): array
    {
        return ['increment_id' => 'Order number', 'customer_id' => 'Customer ID'];
    }
}
