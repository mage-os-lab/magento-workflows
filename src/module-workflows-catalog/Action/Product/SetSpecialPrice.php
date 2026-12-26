<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsCatalog\Model\Attribute\DateParser;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;

/**
 * product.set_special_price — sets or clears a product's special price
 * together with its from/to dates. The three are always written together, so
 * no old end date lingers. A configurable product has no price of its own:
 * its variants get it.
 */
class SetSpecialPrice extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MAX_PRICE = 99999999;

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly StoreScope $storeScope,
        private readonly DateParser $dateParser,
        private readonly ProductWriter $productWriter,
        private readonly ProductRepositoryInterface $productRepository
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_special_price';
    }

    public function getLabel(): string
    {
        return (string)__('Set Special Price');
    }

    public function getDescription(): string
    {
        return (string)__('Sets the sale price of a product, or ends the sale.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        $forNewPrice = ['clear' => ['', '0', 'false']];
        return [
            [
                'name' => 'clear',
                'label' => (string)__('End the sale'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string)__('Removes the special price and its dates.'),
                'step_title' => (string)__('End the Sale'),
            ],
            [
                'name' => 'price',
                'label' => (string)__('Special price'),
                'type' => 'text',
                'kind' => 'money',
                'required' => true,
                'depends' => $forNewPrice,
                'placeholder' => '19.90',
                'help' => (string)__('For a configurable product, all its variants get this price.'),
                'step_title' => (string)__('Set Special Price to %1'),
            ],
            [
                'name' => 'from_date',
                'label' => (string)__('First day'),
                'type' => 'text',
                'required' => false,
                'depends' => $forNewPrice,
                'placeholder' => 'today',
                'help' => (string)__('A date like 2026-12-24, or today. Leave empty to start now.'),
            ],
            [
                'name' => 'to_date',
                'label' => (string)__('Last day'),
                'type' => 'text',
                'required' => false,
                'depends' => $forNewPrice,
                'placeholder' => '+14 days',
                'help' => (string)__('A date, or a time span like +14 days. Leave empty for no end.'),
            ],
            $this->productTarget->getField(),
            $this->storeScope->getField(),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return array_fill_keys([ProductTarget::FIELD, 'from_date', 'to_date'], self::OPTIONAL);
    }

    public function getOutputFields(): array
    {
        return [
            'sku' => (string)__('Product SKU'),
            'special_price' => (string)__('Special price'),
            'special_from_date' => (string)__('First day'),
            'special_to_date' => (string)__('Last day'),
            'product_count' => (string)__('Number of changed products'),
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
        if (!$this->boolConfig($config, 'clear') && $this->stringConfig($config, 'price') === null) {
            return $this->missingConfig('price');
        }
        try {
            $storeId = $this->storeScope->resolve($config, $ctx);
            $attributes = $this->buildAttributes($config, $storeId);
            $product = $this->productTarget->resolve($config, $ctx, $storeId);
            $products = $this->getPricedProducts($product, $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $sku = (string)$product->getSku();
        $output = ['sku' => $sku, 'product_count' => count($products), 'store_id' => $storeId] + $attributes;
        // A store view can still get values of its own that are the same for now
        if (!$this->storeScope->hasOwnValues($storeId) && $this->isSet($products, $attributes)) {
            return ActionResult::skipped($attributes['special_price'] === null
                ? (string)__('Product %1 has no special price.', $sku)
                : (string)__('Product %1 already has this special price.', $sku));
        }
        if ($simulate) {
            $scope = $this->storeScope->getName($storeId);
            return $this->simulated($attributes['special_price'] === null
                ? (string)__('Remove the special price of product %1 for %2', $sku, $scope)
                : (string)__(
                    'Set the special price of product %1 to %2 for %3, from %4 to %5',
                    $sku,
                    $attributes['special_price'],
                    $scope,
                    $attributes['special_from_date'] ?? __('now'),
                    $attributes['special_to_date'] ?? __('no end')
                ), $output);
        }
        try {
            $this->productWriter->write($products, $attributes, $storeId);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The special price could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @param Product[] $products
     * @param array{special_price: float|null, special_from_date: string|null, special_to_date: string|null} $wanted
     */
    private function isSet(array $products, array $wanted): bool
    {
        $day = static fn (mixed $date): string => substr((string)$date, 0, 10);
        foreach ($products as $product) {
            $price = $product->getData('special_price');
            $from = $day($product->getData('special_from_date'));
            $isFromRight = $wanted['special_from_date'] === null
                // Without a first day it counts from now on
                ? $from <= gmdate('Y-m-d')
                : $from === $day($wanted['special_from_date']);
            $isSame = $wanted['special_price'] === null
                ? $price === null || $price === ''
                : is_numeric($price) && abs((float)$price - $wanted['special_price']) < 0.0001 && $isFromRight
                    && $day($product->getData('special_to_date')) === $day($wanted['special_to_date']);
            if (!$isSame) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return Product[]
     * @throws LocalizedException
     */
    private function getPricedProducts(Product $product, int $storeId): array
    {
        if ($product->getTypeId() === 'grouped') {
            throw new LocalizedException(
                __('Product %1 is a grouped product and has no price of its own.', $product->getSku())
            );
        }
        if ($product->getTypeId() !== 'configurable') {
            return [$product];
        }
        $variants = [];
        foreach ($product->getTypeInstance()->getChildrenIds($product->getId()) as $variantIds) {
            foreach ($variantIds as $variantId) {
                /** @var Product $variant */
                $variant = $this->productRepository->getById((int)$variantId, false, $storeId, true);
                $variants[] = $variant;
            }
        }
        if ($variants === []) {
            throw new LocalizedException(__('Product %1 has no variants.', $product->getSku()));
        }
        return $variants;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{special_price: float|null, special_from_date: string|null, special_to_date: string|null}
     * @throws LocalizedException
     */
    private function buildAttributes(array $config, int $storeId): array
    {
        if ($this->boolConfig($config, 'clear')) {
            return ['special_price' => null, 'special_from_date' => null, 'special_to_date' => null];
        }

        $price = (string)$this->stringConfig($config, 'price');
        if (!is_numeric($price)) {
            throw new LocalizedException(__('"%1" is not a price. Use a number like 19.90.', $price));
        }
        if ((float)$price < 0 || (float)$price > self::MAX_PRICE) {
            throw new LocalizedException(__('The special price must be between 0 and %1.', self::MAX_PRICE));
        }
        $from = $this->stringConfig($config, 'from_date');
        $from = $from !== null ? $this->dateParser->parse($from, $storeId) : null;
        $to = $this->stringConfig($config, 'to_date');
        $to = $to !== null ? $this->dateParser->parse($to, $storeId) : null;
        if ($from !== null && $to !== null && $from > $to) {
            throw new LocalizedException(__('The first day must be before the last day.'));
        }
        return ['special_price' => (float)$price, 'special_from_date' => $from, 'special_to_date' => $to];
    }
}
