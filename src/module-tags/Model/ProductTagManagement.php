<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Tags\Api\ProductTagManagementInterface;
use MageOS\Tags\Api\TagManagementInterface;

class ProductTagManagement implements ProductTagManagementInterface
{
    public function __construct(
        private readonly TagManagementInterface $tagManagement,
        private readonly ProductResource $productResource
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getList(string $sku): array
    {
        return $this->tagManagement->getList(TagManagementInterface::TYPE_PRODUCT, $this->getId($sku));
    }

    /**
     * @inheritDoc
     */
    public function add(string $sku, array $tags): array
    {
        return $this->tagManagement->add(TagManagementInterface::TYPE_PRODUCT, $this->getId($sku), $tags);
    }

    /**
     * @inheritDoc
     */
    public function remove(string $sku, array $tags): array
    {
        return $this->tagManagement->remove(TagManagementInterface::TYPE_PRODUCT, $this->getId($sku), $tags);
    }

    /**
     * @inheritDoc
     */
    public function replace(string $sku, array $tags): array
    {
        return $this->tagManagement->replace(TagManagementInterface::TYPE_PRODUCT, $this->getId($sku), $tags);
    }

    /**
     * @throws NoSuchEntityException
     */
    private function getId(string $sku): int
    {
        $productId = (int) $this->productResource->getIdBySku($sku);
        if ($productId === 0) {
            throw new NoSuchEntityException(__('There\'s no product with the SKU "%1".', $sku));
        }
        return $productId;
    }
}
