<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;

/**
 * product.set_categories — adds a product to categories, removes it from them,
 * or replaces all its categories. The result is worked out from the categories
 * the product has now, so running twice changes nothing.
 */
class SetCategories extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MODE_ADD = 'add';
    private const MODE_REMOVE = 'remove';
    private const MODE_REPLACE = 'replace';

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryLinkManagementInterface $categoryLinkManagement,
        private readonly AdminScope $adminScope,
        private readonly ProductWriter $productWriter
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_categories';
    }

    public function getLabel(): string
    {
        return (string)__('Set Product Categories');
    }

    public function getDescription(): string
    {
        return (string)__('Adds a product to categories or removes it from them.');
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
                        'label' => (string)__('Add to these categories'),
                        'step_title' => (string)__('Add Product to Categories'),
                    ],
                    [
                        'value' => self::MODE_REMOVE,
                        'label' => (string)__('Remove from these categories'),
                        'step_title' => (string)__('Remove Product from Categories'),
                    ],
                    [
                        'value' => self::MODE_REPLACE,
                        'label' => (string)__('Replace all categories with these'),
                        'step_title' => (string)__('Replace Product Categories'),
                    ],
                ],
            ],
            [
                'name' => 'category_ids',
                'label' => (string)__('Categories'),
                'type' => 'multiselect',
                'required' => true,
                'options_search' => ['source' => 'categories', 'min_chars' => 0],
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
            'category_ids' => (string)__('IDs of the categories the product is in now'),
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
        if ($this->stringConfig($config, 'category_ids') === null) {
            return $this->missingConfig('category_ids');
        }
        $mode = (string)$this->stringConfig($config, 'mode', self::MODE_ADD);
        if (!in_array($mode, [self::MODE_ADD, self::MODE_REMOVE, self::MODE_REPLACE], true)) {
            return ActionResult::failure((string)__('"%1" is not possible here. Use add, remove or replace.', $mode));
        }
        try {
            $names = $this->loadCategoryNames((string)$this->stringConfig($config, 'category_ids'), $mode);
            $product = $this->productTarget->resolve($config, $ctx);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $sku = (string)$product->getSku();
        $current = array_map('intval', (array)$product->getCategoryIds());
        $target = match ($mode) {
            self::MODE_ADD => array_values(array_unique(array_merge($current, array_keys($names)))),
            self::MODE_REMOVE => array_values(array_diff($current, array_keys($names))),
            self::MODE_REPLACE => array_keys($names),
        };
        $output = ['sku' => $sku, 'mode' => $mode, 'category_ids' => $target];
        if ($simulate) {
            $list = implode(', ', $names);
            return $this->simulated((string)match ($mode) {
                self::MODE_ADD => __('Add product %1 to %2', $sku, $list),
                self::MODE_REMOVE => __('Remove product %1 from %2', $sku, $list),
                self::MODE_REPLACE => __('Put product %1 only into %2', $sku, $list),
            }, $output);
        }
        if (array_diff($current, $target) === [] && array_diff($target, $current) === []) {
            return ActionResult::skipped((string)__('The categories of product %1 are already right.', $sku));
        }
        try {
            $this->adminScope->run(
                fn (): bool => $this->categoryLinkManagement->assignProductToCategories($sku, $target)
            );
            $this->productWriter->refresh([$product]);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The categories could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @return array<int, string> category ID => name
     * @throws LocalizedException
     */
    private function loadCategoryNames(string $categoryIds, string $mode): array
    {
        $names = [];
        foreach (array_map('trim', explode(',', $categoryIds)) as $id) {
            if ($id === '') {
                continue;
            }
            if (!ctype_digit($id) || (int)$id === 0) {
                throw new LocalizedException(__('"%1" is not the ID of a category.', $id));
            }
            try {
                $names[(int)$id] = (string)$this->categoryRepository->get((int)$id, 0)->getName();
            } catch (NoSuchEntityException $e) {
                if ($mode !== self::MODE_REMOVE) {
                    throw new NoSuchEntityException(__('The category with the ID %1 does not exist.', $id), $e);
                }
                $names[(int)$id] = (string)$id;
            }
        }
        if ($names === []) {
            throw new LocalizedException(__('Choose at least one category.'));
        }
        return $names;
    }
}
