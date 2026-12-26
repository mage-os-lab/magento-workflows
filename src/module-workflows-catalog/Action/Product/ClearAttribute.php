<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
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
 * product.clear_attribute — removes the value of one attribute. For a store
 * view that means its own value: the one for all store views applies again.
 */
class ClearAttribute extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    /** Not marked as required, but a product without them is broken */
    private const NEVER_EMPTY = ['visibility', 'url_key'];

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
        return 'product.clear_attribute';
    }

    public function getLabel(): string
    {
        return (string)__('Clear Product Attribute');
    }

    public function getDescription(): string
    {
        return (string)__('Removes the value of a product attribute, for example an old badge or sale date.');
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
                'help' => (string)__('Required attributes such as the name can\'t be cleared.'),
                'options_search' => ['source' => 'product_attributes', 'min_chars' => 0],
            ],
            $this->productTarget->getField(),
            ['help' => (string)__('A single store view then shows the value for all store views again.')]
                + $this->storeScope->getField(),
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
        try {
            $attribute = $this->attributes->get($attributeCode);
            $storeId = $this->storeScope->resolve($config, $ctx);
            $this->checkMayBeEmpty($attribute, $storeId);
            $product = $this->productTarget->resolve($config, $ctx, $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $label = (string)$attribute->getDefaultFrontendLabel() ?: $attributeCode;
        $output = [
            'sku' => (string)$product->getSku(),
            'attribute_code' => $attributeCode,
            'previous_value' => $this->valueParser->format($attribute, $product->getData($attributeCode)),
            'store_id' => $storeId,
        ];
        $scope = $this->storeScope->getName($storeId);
        if ($simulate) {
            return $this->simulated(
                (string)__('Clear "%1" of product %2 for %3', $label, $output['sku'], $scope),
                $output
            );
        }
        try {
            $cleared = $this->productWriter->clear($product, $attribute, $storeId);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The attribute could not be cleared: %1', $e->getMessage()), $e);
        }
        return $cleared
            ? ActionResult::success($output)
            : ActionResult::skipped((string)__(
                'Product %1 has no own value in "%2" for %3.',
                $output['sku'],
                $label,
                $scope
            ));
    }

    /**
     * @throws LocalizedException
     */
    private function checkMayBeEmpty(Attribute $attribute, int $storeId): void
    {
        $code = (string)$attribute->getAttributeCode();
        $hasFallback = $this->storeScope->hasOwnValues($storeId) && !$attribute->isScopeGlobal();
        if (!$hasFallback && ($attribute->getIsRequired() || in_array($code, self::NEVER_EMPTY, true))) {
            throw new LocalizedException(__(
                '"%1" can\'t be empty.',
                (string)$attribute->getDefaultFrontendLabel() ?: $code
            ));
        }
    }
}
