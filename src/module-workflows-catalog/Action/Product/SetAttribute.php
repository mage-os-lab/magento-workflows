<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueParser;
use MageOS\WorkflowsCatalog\Model\Attribute\WritableAttributes;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;

/**
 * product.set_attribute — writes one attribute of a product without saving the
 * whole product. The value is checked against the attribute first: names of
 * options, numbers, dates and unique values.
 */
class SetAttribute extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const PRICES = ['price', 'special_price', 'special_from_date', 'special_to_date'];

    public function __construct(
        private readonly WritableAttributes $attributes,
        private readonly ValueParser $valueParser,
        private readonly ProductTarget $productTarget,
        private readonly StoreScope $storeScope,
        private readonly ProductWriter $productWriter
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_attribute';
    }

    public function getLabel(): string
    {
        return (string)__('Set Product Attribute');
    }

    public function getDescription(): string
    {
        return (string)__('Changes one attribute of a product, for example its color or tax class.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'attribute_code',
                'label' => (string)__('Attribute'),
                'type' => 'select',
                'required' => true,
                'options_search' => ['source' => 'product_attributes', 'min_chars' => 0],
            ],
            [
                'name' => 'value',
                'label' => (string)__('New value'),
                'type' => 'text',
                'required' => true,
                'help' => (string)__(
                    'For a list, enter the name of the option, such as Red. Separate several options with commas. '
                    . 'Dates look like 2026-12-24 or +30 days.'
                ),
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
        return [ProductTarget::FIELD => self::OPTIONAL];
    }

    public function getOutputFields(): array
    {
        return [
            'sku' => (string)__('Product SKU'),
            'value' => (string)__('New value'),
            'previous_value' => (string)__('Previous value'),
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
        $attributeCode = $this->stringConfig($config, 'attribute_code');
        if ($attributeCode === null) {
            return $this->missingConfig('attribute_code');
        }
        $value = $this->stringConfig($config, 'value');
        try {
            $attribute = $this->attributes->get($attributeCode);
            if ($value === null) {
                return $this->missingConfig('value');
            }
            $storeId = $this->storeScope->resolve($config, $ctx);
            $product = $this->productTarget->resolve($config, $ctx, $storeId);
            $this->checkApplies($attribute, $product);
            $stored = $this->valueParser->parse($attribute, $value, $storeId);
            if ($attributeCode === 'url_key') {
                $stored = $product->formatUrlKey((string)$stored);
                if ($stored === '') {
                    throw new LocalizedException(
                        __('"%1" can\'t be part of an address. Use letters and digits.', $value)
                    );
                }
            }
            $this->checkUnique($attribute, $product, $stored);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $output = [
            'sku' => (string)$product->getSku(),
            'attribute_code' => $attributeCode,
            'value' => $this->valueParser->format($attribute, $stored),
            'previous_value' => $this->valueParser->format($attribute, $product->getData($attributeCode)),
            'store_id' => $storeId,
        ];
        // A store view can still get a value of its own that is the same for now
        if ($output['previous_value'] === $output['value'] && !$this->storeScope->hasOwnValues($storeId)) {
            return ActionResult::skipped((string)__(
                'Product %1 already has "%2" as "%3".',
                $output['sku'],
                $output['value'],
                $attribute->getDefaultFrontendLabel() ?: $attributeCode
            ));
        }
        if ($simulate) {
            return $this->simulated((string)__(
                'Set "%1" of product %2 to "%3" for %4',
                $attribute->getDefaultFrontendLabel() ?: $attributeCode,
                $output['sku'],
                $output['value'],
                $this->storeScope->getName($storeId)
            ), $output);
        }
        try {
            $this->productWriter->write([$product], [$attributeCode => $stored], $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The attribute could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @throws LocalizedException when the value would be stored but never shown
     */
    private function checkApplies(Attribute $attribute, Product $product): void
    {
        $code = (string)$attribute->getAttributeCode();
        if ($product->getTypeId() === 'configurable' && in_array($code, self::PRICES, true)) {
            throw new LocalizedException(
                __('Product %1 has the prices of its variants. Change those instead.', $product->getSku())
            );
        }
        $types = (array)$attribute->getApplyTo();
        if (!isset($product->getTypeInstance()->getSetAttributes($product)[$code])
            || ($types !== [] && !in_array($product->getTypeId(), $types, true))
        ) {
            throw new LocalizedException(__(
                'Product %1 has no attribute "%2". Its attribute set or product type doesn\'t include it.',
                $product->getSku(),
                $attribute->getDefaultFrontendLabel() ?: $code
            ));
        }
    }

    /**
     * @throws LocalizedException
     */
    private function checkUnique(Attribute $attribute, Product $product, string|int|float $value): void
    {
        if (!$attribute->getIsUnique()) {
            return;
        }
        $candidate = clone $product;
        $candidate->setData((string)$attribute->getAttributeCode(), $value);
        /** @var ProductResource $resource */
        $resource = $product->getResource();
        if (!$resource->checkAttributeUniqueValue($attribute, $candidate)) {
            throw new LocalizedException(__(
                'Another product already has the value "%1" for "%2".',
                $value,
                $attribute->getDefaultFrontendLabel() ?: $attribute->getAttributeCode()
            ));
        }
    }
}
