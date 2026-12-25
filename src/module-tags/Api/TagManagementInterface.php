<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api;

/**
 * The tags of an order, a customer or a product. Upper and lower case make no
 * difference, the first spelling is kept. For the team only: never show tags
 * in the storefront.
 *
 * Every change dispatches the event "mageos_tags_changed", see
 * \MageOS\Tags\Model\TagWriter.
 *
 * @api
 */
interface TagManagementInterface
{
    public const TYPE_ORDER = 'order';
    public const TYPE_CUSTOMER = 'customer';
    public const TYPE_PRODUCT = 'product';

    /**
     * Get the tags
     *
     * @param string $type order, customer or product
     * @param int $recordId
     * @return string[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getList(string $type, int $recordId): array;

    /**
     * Add tags. Those the record already has stay as they are.
     *
     * @param string $type order, customer or product
     * @param int $recordId
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function add(string $type, int $recordId, array $tags): array;

    /**
     * Remove tags. Those the record doesn't have are ignored.
     *
     * @param string $type order, customer or product
     * @param int $recordId
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function remove(string $type, int $recordId, array $tags): array;

    /**
     * Replace all tags. An empty list removes them all.
     *
     * @param string $type order, customer or product
     * @param int $recordId
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function replace(string $type, int $recordId, array $tags): array;
}
