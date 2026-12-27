<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use MageOS\Tags\Api\Data\TagInterface;

class TagUsage implements TagInterface
{
    public function __construct(
        private readonly string $name = '',
        private readonly int $orders = 0,
        private readonly int $customers = 0,
        private readonly int $products = 0
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @inheritDoc
     */
    public function getOrders(): int
    {
        return $this->orders;
    }

    /**
     * @inheritDoc
     */
    public function getCustomers(): int
    {
        return $this->customers;
    }

    /**
     * @inheritDoc
     */
    public function getProducts(): int
    {
        return $this->products;
    }
}
