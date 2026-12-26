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
     * Variant events run on the configurable parent. The original child ID
     * stays unambiguous even if a SKU changes before the queue catches up.
     *
     * @throws LocalizedException
     */
    public function changedVariant(ExecutionContextInterface $ctx): Product
    {
        $id = $ctx->getTrigger()['variant_id'] ?? null;
        if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || (int) $id < 1
            || (int) $id === $ctx->getExecution()->getEntityId()
        ) {
            throw new LocalizedException(__('No variant was supplied. Choose a linked variant to test this step.'));
        }
        try {
            $variant = $this->productRepository->getById((int) $id, false, 0, true);
        } catch (NoSuchEntityException $e) {
            throw new LocalizedException(__('The variant with ID %1 no longer exists.', $id), $e);
        }
        if (!$variant instanceof Product || $variant->getTypeId() === 'configurable') {
            throw new LocalizedException(__('Product %1 is not a variant.', $id));
        }
        return $variant;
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
