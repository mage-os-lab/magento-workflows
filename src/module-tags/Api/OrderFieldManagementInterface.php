<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api;

use MageOS\Tags\Api\Data\OrderFieldInterface;

/**
 * Custom fields of an order: names and values the team chooses. The customer
 * never sees them.
 *
 * @api
 */
interface OrderFieldManagementInterface
{
    /**
     * Get the fields
     *
     * @param int $orderId
     * @return \MageOS\Tags\Api\Data\OrderFieldInterface[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getList(int $orderId): array;

    /**
     * Set the value of a field, and create the field if the order doesn't have it yet
     *
     * @param int $orderId
     * @param string $name name or code
     * @param string $value
     * @return \MageOS\Tags\Api\Data\OrderFieldInterface
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function set(int $orderId, string $name, string $value): OrderFieldInterface;

    /**
     * Remove a field
     *
     * @param int $orderId
     * @param string $name name or code
     * @return bool false when the order doesn't have it
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function remove(int $orderId, string $name): bool;
}
