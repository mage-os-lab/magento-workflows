<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\LoopItems;

/**
 * Which product an action changes: the one the workflow runs on, or the one
 * with the SKU from the step, such as {{ item.sku }} in a loop.
 */
class ProductTarget
{
    public const FIELD = 'sku';

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly LoopItems $loopItems
    ) {
    }

    /**
     * @return array<string, mixed> getConfigForm() field
     */
    public function getField(): array
    {
        return [
            'name' => self::FIELD,
            'label' => (string)__('Product SKU'),
            'type' => 'text',
            'required' => false,
            'record' => Product::ENTITY,
            'without_record' => (string)__('Enter a product SKU. This step doesn\'t run on a product.'),
            'help' => (string)__('Leave empty for the product of the workflow or of the current list item.'),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @throws LocalizedException
     * @throws MissingRecordException when the product of the workflow or of the current item was deleted
     */
    public function resolve(array $config, ExecutionContextInterface $ctx, int $storeId = 0): Product
    {
        $sku = trim((string)($config[self::FIELD] ?? ''));
        try {
            if ($sku !== '') {
                $product = $this->productRepository->get($sku, false, $storeId, true);
            } else {
                $productId = $this->loopItems->findRecordId(Product::ENTITY, $ctx)
                    ?? throw new LocalizedException(__('Enter a product SKU. This step doesn\'t run on a product.'));
                $product = $this->productRepository->getById($productId, false, $storeId, true);
            }
        } catch (NoSuchEntityException $e) {
            if ($sku === '') {
                throw new MissingRecordException((string)__('Product %1 no longer exists.', $productId), 0, $e);
            }
            $message = __('There is no product with the SKU "%1".', $sku);
            throw $sku === (string)$ctx->resolvePath('item.sku')
                ? new MissingRecordException((string)$message, 0, $e)
                : new NoSuchEntityException($message, $e);
        }
        if (!$product instanceof Product) {
            throw new LocalizedException(__('Product %1 can\'t be changed.', $product->getSku()));
        }
        return $product;
    }
}
