<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Category;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueParser;
use MageOS\WorkflowsCatalog\Model\Attribute\WritableAttributes;
use MageOS\WorkflowsCatalog\Model\Category\CategoryWriter;

/**
 * category.set_attribute — sets or clears one attribute of a category, such as
 * its description or whether it is shown.
 */
class SetAttribute extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    public const ENTITY_TYPE = 'catalog_category';

    private const MODE_SET = 'set';
    private const MODE_CLEAR = 'clear';

    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly WritableAttributes $attributes,
        private readonly ValueParser $valueParser,
        private readonly StoreScope $storeScope,
        private readonly CategoryWriter $categoryWriter,
        private readonly LoopItems $loopItems
    ) {
    }

    public function getCode(): string
    {
        return 'category.set_attribute';
    }

    public function getLabel(): string
    {
        return (string)__('Set Category Attribute');
    }

    public function getDescription(): string
    {
        return (string)__('Changes or clears one attribute of a category, for example its description.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'category_id',
                'label' => (string)__('Category'),
                'type' => 'select',
                'required' => false,
                'help' => (string)__('Leave empty for the category of the workflow or of the current list item.'),
                'options_search' => ['source' => 'categories', 'min_chars' => 0],
            ],
            [
                'name' => 'attribute_code',
                'label' => (string)__('Attribute'),
                'type' => 'select',
                'required' => true,
                'options_search' => ['source' => 'category_attributes', 'min_chars' => 0],
            ],
            [
                'name' => 'mode',
                'label' => (string)__('What to do'),
                'type' => 'select',
                'required' => false,
                'default' => self::MODE_SET,
                'options' => [
                    ['value' => self::MODE_SET, 'label' => (string)__('Set a new value')],
                    [
                        'value' => self::MODE_CLEAR,
                        'label' => (string)__('Clear the value'),
                        'step_title' => (string)__('Clear Category Attribute'),
                    ],
                ],
            ],
            [
                'name' => 'value',
                'label' => (string)__('New value'),
                'type' => 'textarea',
                'required' => true,
                'depends' => ['mode' => [self::MODE_SET]],
                'help' => (string)__('For a list, enter the name of the option, such as Yes.'),
            ],
            $this->storeScope->getField(),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['category_id' => self::OPTIONAL];
    }

    public function getOutputFields(): array
    {
        return [
            'category_id' => (string)__('Category ID'),
            'name' => (string)__('Category name'),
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
        $clear = $this->stringConfig($config, 'mode') === self::MODE_CLEAR;
        $value = $this->stringConfig($config, 'value');
        if (!$clear && $value === null) {
            return $this->missingConfig('value');
        }
        try {
            $attribute = $this->attributes->get($attributeCode);
            $storeId = $this->storeScope->resolve($config, $ctx);
            $hasFallback = $this->storeScope->hasOwnValues($storeId) && !$attribute->isScopeGlobal();
            if ($clear && $attribute->getIsRequired() && !$hasFallback) {
                throw new LocalizedException(__('"%1" can\'t be empty.', $this->label($attribute)));
            }
            $category = $this->loadCategory($ctx, $config, $storeId);
            $stored = $clear ? null : $this->valueParser->parse($attribute, (string)$value, $storeId);
        } catch (LocalizedException | \InvalidArgumentException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $output = [
            'category_id' => (int)$category->getId(),
            'name' => (string)$category->getName(),
            'attribute_code' => $attributeCode,
            'value' => $this->valueParser->format($attribute, $stored),
            'previous_value' => $this->valueParser->format($attribute, $category->getData($attributeCode)),
            'store_id' => $storeId,
        ];
        $scope = $this->storeScope->getName($storeId);
        // A store view can still get a value of its own that is the same for now
        if (!$clear && $output['previous_value'] === $output['value'] && !$this->storeScope->hasOwnValues($storeId)) {
            return ActionResult::skipped((string)__(
                'Category %1 already has "%2" as "%3".',
                $output['name'],
                $output['value'],
                $this->label($attribute)
            ));
        }
        if ($simulate) {
            return $this->simulated((string)($clear
                ? __('Clear "%1" of category %2 for %3', $this->label($attribute), $output['name'], $scope)
                : __(
                    'Set "%1" of category %2 to "%3" for %4',
                    $this->label($attribute),
                    $output['name'],
                    $output['value'],
                    $scope
                )), $output);
        }
        try {
            if (!$clear) {
                $this->categoryWriter->write((int)$category->getId(), [$attributeCode => $stored], $storeId);
            } elseif (!$this->categoryWriter->clear($category, $attribute, $storeId)) {
                return ActionResult::skipped((string)__(
                    'Category %1 has no own value in "%2" for %3.',
                    $output['name'],
                    $this->label($attribute),
                    $scope
                ));
            }
        } catch (\Exception $e) {
            return $this->saveFailed($e->getMessage(), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @param array<string, mixed> $config
     * @throws LocalizedException
     */
    private function loadCategory(ExecutionContextInterface $ctx, array $config, int $storeId): Category
    {
        $categoryId = $this->stringConfig($config, 'category_id')
            ?? (string)$this->loopItems->findRecordId(self::ENTITY_TYPE, $ctx);
        if ($categoryId === '') {
            throw new LocalizedException(__('Choose a category.'));
        }
        if (!ctype_digit($categoryId)) {
            throw new LocalizedException(__('"%1" is not the ID of a category.', $categoryId));
        }
        try {
            /** @var Category $category */
            $category = $this->categoryRepository->get((int)$categoryId, $storeId);
        } catch (NoSuchEntityException $e) {
            throw new NoSuchEntityException(__('The category with the ID %1 does not exist.', $categoryId), $e);
        }
        return $category;
    }

    private function label(Attribute $attribute): string
    {
        return (string)$attribute->getDefaultFrontendLabel() ?: (string)$attribute->getAttributeCode();
    }
}
