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
        return (string)__('Sells a product on more websites, or stops selling it on some.');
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
                'name' => 'website_ids',
                'label' => (string)__('Websites'),
                'type' => 'multiselect',
                'required' => true,
                'options' => $this->websites->all(),
            ],
            $this->productTarget->getField(),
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
        $names = array_column($this->websites->all(), 'label', 'value');
        foreach ($ids as $id) {
            if (!isset($names[$id])) {
                return ActionResult::failure((string)__('There is no website with the ID "%1".', $id));
            }
        }
        try {
            $product = $this->productTarget->resolve($config, $ctx);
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
        $output = [
            'sku' => $sku,
            'mode' => $mode,
            'website_ids' => array_values(array_diff(array_merge($current, $add), $remove)),
        ];
        if ($simulate) {
            $list = implode(', ', array_intersect_key($names, array_flip($chosen)));
            return $this->simulated((string)match ($mode) {
                self::MODE_ADD => __('Add product %1 to %2', $sku, $list),
                self::MODE_REMOVE => __('Remove product %1 from %2', $sku, $list),
                self::MODE_REPLACE => __('Put product %1 only on %2', $sku, $list),
            }, $output);
        }
        if ($add === [] && $remove === []) {
            return ActionResult::skipped((string)__('The websites of product %1 are already right.', $sku));
        }
        try {
            $this->productWriter->changeWebsites($product, $add, $remove);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The websites could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }
}
