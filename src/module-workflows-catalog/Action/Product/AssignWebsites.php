<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCatalog\Model\Option\WebsiteOptionSource;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;

/**
 * product.assign_websites — adds a product to websites, removes it from them,
 * or replaces all its websites. An unknown website is an error, so a deleted
 * one can't quietly take a product out of the shop.
 */
class AssignWebsites extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MODE_ADD = 'add';
    private const MODE_REMOVE = 'remove';
    private const MODE_REPLACE = 'replace';
    private const PRODUCT = 'product';
    private const VARIANT = 'variant';
    private const WITH_VARIANTS = 'with_variants';

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly WebsiteOptionSource $websites,
        private readonly ProductWriter $productWriter
    ) {
    }

    public function getCode(): string
    {
        return 'product.assign_websites';
    }

    public function getLabel(): string
    {
        return (string)__('Set Product Websites');
    }

    public function getDescription(): string
    {
        return (string)__('Choose where to list a product. Its status, visibility and stock stay the same.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => (string)__('What to do'),
                'type' => 'select',
                'required' => false,
                'default' => self::MODE_ADD,
                'options' => [
                    [
                        'value' => self::MODE_ADD,
                        'label' => (string)__('Add to these websites'),
                        'step_title' => (string)__('Add Product to Websites'),
                    ],
                    [
                        'value' => self::MODE_REMOVE,
                        'label' => (string)__('Remove from these websites'),
                        'step_title' => (string)__('Remove Product from Websites'),
                    ],
                    [
                        'value' => self::MODE_REPLACE,
                        'label' => (string)__('Replace all websites with these'),
                        'step_title' => (string)__('Replace Product Websites'),
                    ],
                ],
            ],
            [
                'name' => 'target',
                'label' => (string)__('Which product?'),
                'type' => 'select',
                'default' => self::PRODUCT,
                'options' => [
                    ['value' => self::PRODUCT, 'label' => (string)__('Product only')],
                    ['value' => self::WITH_VARIANTS, 'label' => (string)__('Product and all its variants')],
                    ['value' => self::VARIANT, 'label' => (string)__('Changed variant only')],
                ],
            ],
            [
                'name' => 'website_ids',
                'label' => (string)__('Websites'),
                'type' => 'multiselect',
                'required' => true,
                'options' => $this->websites->all(),
            ],
            $this->productTarget->getField() + ['depends' => ['target' => [self::PRODUCT, self::WITH_VARIANTS]]],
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
            'website_ids' => (string)__('IDs of the websites the product is on now'),
            'previous_website_ids' => (string)__('Website IDs before this step'),
            'variants_added' => (string)__('Number of variants added to at least one website'),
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
        $ids = array_filter(
            array_map('trim', explode(',', (string)$this->stringConfig($config, 'website_ids'))),
            static fn (string $id): bool => $id !== ''
        );
        if ($ids === []) {
            return $this->missingConfig('website_ids');
        }
        $mode = (string)$this->stringConfig($config, 'mode', self::MODE_ADD);
        if (!in_array($mode, [self::MODE_ADD, self::MODE_REMOVE, self::MODE_REPLACE], true)) {
            return ActionResult::failure((string)__('"%1" is not possible here. Use add, remove or replace.', $mode));
        }
        $target = (string) $this->stringConfig($config, 'target', self::PRODUCT);
        if (!in_array($target, [self::PRODUCT, self::WITH_VARIANTS, self::VARIANT], true)) {
            return ActionResult::failure((string) __('Choose which product to change.'));
        }
        if ($target === self::WITH_VARIANTS && $mode !== self::MODE_ADD) {
            return ActionResult::failure((string) __('You can only include all variants when adding to websites.'));
        }
        $names = array_column($this->websites->all(), 'label', 'value');
        foreach ($ids as $id) {
            if (!isset($names[$id])) {
                return ActionResult::failure((string)__('There is no website with the ID "%1".', $id));
            }
        }
        try {
            $product = $target === self::VARIANT
                ? $this->productTarget->changedVariant($ctx)
                : $this->productTarget->resolve($config, $ctx);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $sku = (string)$product->getSku();
        $chosen = array_values(array_unique(array_map('intval', $ids)));
        $current = array_map('intval', (array)$product->getWebsiteIds());
        $add = $mode === self::MODE_REMOVE ? [] : array_values(array_diff($chosen, $current));
        $remove = match ($mode) {
            self::MODE_ADD => [],
            self::MODE_REMOVE => array_values(array_intersect($current, $chosen)),
            self::MODE_REPLACE => array_values(array_diff($current, $chosen)),
        };
        $missing = $target === self::WITH_VARIANTS ? $this->productWriter->missingVariants($product, $chosen) : [];
        $count = $missing ? count(array_unique(array_merge(...array_values($missing)))) : 0;
        $output = [
            'sku' => $sku,
            'mode' => $mode,
            'previous_website_ids' => $current,
            'website_ids' => array_values(array_diff(array_merge($current, $add), $remove)),
            'variants_added' => $count,
        ];
        if ($add === [] && $remove === [] && $missing === []) {
            $message = (string) __('No change. %1 already has the selected website settings.', $sku);
            return $simulate ? $this->simulated($message, $output) : ActionResult::skipped($message);
        }
        if ($simulate) {
            $list = implode(', ', array_intersect_key($names, array_flip($chosen)));
            $summary = match ($mode) {
                self::MODE_ADD => __('Add product %1 to %2', $sku, $list),
                self::MODE_REMOVE => __('Remove product %1 from %2', $sku, $list),
                self::MODE_REPLACE => __('Put product %1 only on %2', $sku, $list),
            };
            if ($count > 0) {
                $summary = $count === 1
                    ? __('List %1 on %2 with one more variant.', $sku, $list)
                    : __('List %1 on %2 with %3 more variants.', $sku, $list, $count);
            }
            return $this->simulated((string) $summary, $output);
        }
        try {
            if ($missing) {
                $this->productWriter->addVariants($product, $missing);
            }
            if ($add || $remove) {
                $this->productWriter->changeWebsites($product, $add, $remove);
            }
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The websites could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }
}
