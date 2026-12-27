<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;

/**
 * product.delete — deletes a product for good. Needs its own permission and a
 * confirmation in the step. A product that is already gone counts as done.
 */
class DeleteProduct extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductTarget $productTarget,
        private readonly Relation $productRelation,
        private readonly UrlFinderInterface $urlFinder,
        private readonly Registry $registry
    ) {
    }

    public function getCode(): string
    {
        return 'product.delete';
    }

    public function getLabel(): string
    {
        return (string)__('Delete Product');
    }

    public function getDescription(): string
    {
        return (string)__('Deletes a product for good. Orders keep their items.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getAclResource(): ?string
    {
        return 'MageOS_Workflows::action_catalog_delete';
    }

    public function getConfigForm(): array
    {
        return [
            $this->productTarget->getField(),
            [
                'name' => 'delete_variants',
                'label' => (string)__('Also delete its variants'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string)__(
                    'For configurable products. Variants that belong to another product, too, are kept.'
                ),
            ],
            [
                'name' => 'confirm',
                'label' => (string)__('Yes, delete the product'),
                'type' => 'boolean',
                'required' => true,
                'help' => (string)__('This can\'t be undone. To only hide a product, disable it instead.'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return [ProductTarget::FIELD => self::OPTIONAL];
    }

    public function getOutputFields(): array
    {
        return [
            'sku' => (string)__('SKU of the deleted product'),
            'name' => (string)__('Name of the deleted product'),
            'url_path' => (string)__('Its former address, for a redirect'),
            'deleted_variants' => (string)__('Number of deleted variants'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function run(ExecutionContextInterface $ctx, array $config, bool $simulate): ActionResultInterface
    {
        if (!$this->boolConfig($config, 'confirm')) {
            return ActionResult::failure((string)__('Confirm in the step that the product may be deleted.'));
        }
        try {
            $product = $this->productTarget->resolve($config, $ctx);
        } catch (NoSuchEntityException | MissingRecordException $e) {
            return ActionResult::skipped($e->getMessage());
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $variantIds = $this->boolConfig($config, 'delete_variants') ? $this->getOwnVariantIds($product) : [];
        $output = [
            'product_id' => (int)$product->getId(),
            'sku' => (string)$product->getSku(),
            'name' => (string)$product->getName(),
            'url_path' => $this->getUrlPath($product, $ctx->getStoreId()),
            'deleted_variants' => count($variantIds),
        ];
        if ($simulate) {
            return $this->simulated(
                $variantIds === []
                    ? (string)__('Delete product %1 (%2)', $output['sku'], $output['name'])
                    : (string)__(
                        'Delete product %1 (%2) and %3 variants',
                        $output['sku'],
                        $output['name'],
                        count($variantIds)
                    ),
                $output
            );
        }
        try {
            // Variants first: if one fails, the next attempt still finds them
            foreach ($variantIds as $variantId) {
                $this->delete($this->productRepository->getById($variantId));
            }
            $this->delete($product);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The product could not be deleted: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    private function delete(ProductInterface $product): void
    {
        // Magento refuses to delete products outside the admin without this flag
        $wasSecure = $this->registry->registry('isSecureArea');
        $this->registry->unregister('isSecureArea');
        $this->registry->register('isSecureArea', true);
        try {
            $this->productRepository->delete($product);
        } finally {
            $this->registry->unregister('isSecureArea');
            if ($wasSecure !== null) {
                $this->registry->register('isSecureArea', $wasSecure);
            }
        }
    }

    /**
     * @return int[] variants of a configurable product that belong to no other product
     */
    private function getOwnVariantIds(Product $product): array
    {
        if ($product->getTypeId() !== 'configurable') {
            return [];
        }
        $variantIds = array_merge([], ...array_values($product->getTypeInstance()->getChildrenIds($product->getId())));
        $parentIds = $variantIds === [] ? [] : $this->productRelation->getRelationsByChildren($variantIds);
        $own = [];
        foreach ($parentIds as $id => $parents) {
            if (array_unique(array_map('intval', $parents)) === [(int)$product->getId()]) {
                $own[] = (int)$id;
            }
        }
        return $own;
    }

    private function getUrlPath(Product $product, int $storeId): string
    {
        $rewrites = $this->urlFinder->findAllByData([
            UrlRewrite::ENTITY_TYPE => 'product',
            UrlRewrite::ENTITY_ID => (int)$product->getId(),
            UrlRewrite::REDIRECT_TYPE => 0,
        ] + ($storeId > 0 ? [UrlRewrite::STORE_ID => $storeId] : []));
        foreach ($rewrites as $rewrite) {
            if (!$rewrite->getMetadata()) { // the others lead through a category
                return (string)$rewrite->getRequestPath();
            }
        }
        return '';
    }
}
