<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api\Data;

/**
 * A tag and how often it is used
 *
 * @api
 */
interface TagInterface
{
    /**
     * Get the name
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Get the number of orders with this tag
     *
     * @return int
     */
    public function getOrders(): int;

    /**
     * Get the number of customers with this tag
     *
     * @return int
     */
    public function getCustomers(): int;

    /**
     * Get the number of products with this tag
     *
     * @return int
     */
    public function getProducts(): int;
}
