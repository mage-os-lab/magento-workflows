<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api;

/**
 * The tags of a product by its SKU, for the REST API. Everything else uses
 * TagManagementInterface.
 *
 * @api
 */
interface ProductTagManagementInterface
{
    /**
     * Get the tags
     *
     * @param string $sku
     * @return string[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getList(string $sku): array;

    /**
     * Add tags. Those the product already has stay as they are.
     *
     * @param string $sku
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function add(string $sku, array $tags): array;

    /**
     * Remove tags. Those the product doesn't have are ignored.
     *
     * @param string $sku
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function remove(string $sku, array $tags): array;

    /**
     * Replace all tags. An empty list removes them all.
     *
     * @param string $sku
     * @param string[] $tags
     * @return string[] all tags afterwards
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function replace(string $sku, array $tags): array;
}
