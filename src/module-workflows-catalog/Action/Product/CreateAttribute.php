<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filter\TranslitUrl;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCatalog\Model\Attribute\AttributeCreator;
use MageOS\WorkflowsCatalog\Model\Option\AttributeSetOptionSource;

/**
 * product.create_attribute — creates a product attribute and adds it to the
 * attribute sets. Needs its own permission, because an attribute changes the
 * catalog for everyone. An attribute that already exists counts as done.
 */
class CreateAttribute extends AbstractAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const WITH_OPTIONS = ['select', 'multiselect'];
    private const SCOPES = [
        'global' => ScopedAttributeInterface::SCOPE_GLOBAL,
        'website' => ScopedAttributeInterface::SCOPE_WEBSITE,
        'store' => ScopedAttributeInterface::SCOPE_STORE,
    ];
    private const MAX_CODE_LENGTH = 60;

    public function __construct(
        private readonly AttributeCreator $attributeCreator,
        private readonly AttributeSetOptionSource $attributeSets,
        private readonly TranslitUrl $translitUrl
    ) {
    }

    public function getCode(): string
    {
        return 'product.create_attribute';
    }

    public function getLabel(): string
    {
        return (string)__('Create Product Attribute');
    }

    public function getDescription(): string
    {
        return (string)__('Adds a new attribute that all products can have.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getAclResource(): ?string
    {
        return 'MageOS_Workflows::action_catalog_create_attribute';
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'label',
                'label' => (string)__('Name'),
                'type' => 'text',
                'required' => true,
                'placeholder' => (string)__('Care instructions'),
            ],
            [
                'name' => 'input',
                'label' => (string)__('Kind of value'),
                'type' => 'select',
                'required' => true,
                'default' => 'text',
                'options' => $this->getInputTypes(),
            ],
            [
                'name' => 'options',
                'label' => (string)__('Options to choose from'),
                'type' => 'tags',
                'required' => true,
                'depends' => ['input' => self::WITH_OPTIONS],
            ],
            [
                'name' => 'scope',
                'label' => (string)__('The value applies to'),
                'type' => 'select',
                'required' => false,
                'default' => 'store',
                'options' => [
                    ['value' => 'global', 'label' => (string)__('The whole shop')],
                    ['value' => 'website', 'label' => (string)__('Each website separately')],
                    ['value' => 'store', 'label' => (string)__('Each store view separately')],
                ],
            ],
            [
                'name' => 'show_on_product_page',
                'label' => (string)__('Show on the product page'),
                'type' => 'boolean',
                'required' => false,
            ],
            [
                'name' => 'attribute_set_ids',
                'label' => (string)__('Attribute sets'),
                'type' => 'multiselect',
                'required' => false,
                'help' => (string)__('Leave empty to add it to all of them.'),
                'options_search' => ['source' => 'product_attribute_sets', 'min_chars' => 0],
            ],
            [
                'name' => 'attribute_code',
                'label' => (string)__('Attribute code'),
                'type' => 'text',
                'required' => false,
                'placeholder' => 'care_instructions',
                'help' => (string)__('Small letters, digits and underscores. Leave empty to build it from the name.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'attribute_code' => (string)__('Attribute code'),
            'created' => (string)__('Created now (1) or already there (0)'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($config, true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function run(array $config, bool $simulate): ActionResultInterface
    {
        $label = $this->stringConfig($config, 'label');
        if ($label === null) {
            return $this->missingConfig('label');
        }
        $input = (string)$this->stringConfig($config, 'input', 'text');
        $scope = self::SCOPES[$this->stringConfig($config, 'scope', 'store')] ?? null;
        $options = in_array($input, self::WITH_OPTIONS, true) ? $this->splitList($config, 'options') : [];
        try {
            if ($scope === null || !in_array($input, array_column($this->getInputTypes(), 'value'), true)) {
                throw new LocalizedException(__('This kind of attribute can\'t be created.'));
            }
            if ($options === [] && in_array($input, self::WITH_OPTIONS, true)) {
                return $this->missingConfig('options');
            }
            $code = $this->buildCode($this->stringConfig($config, 'attribute_code'), $label);
            $setIds = $this->getAttributeSetIds($config);
            $existing = $this->attributeCreator->find($code);
            if ($existing !== null && $existing->getFrontendInput() !== $input) {
                throw new LocalizedException(
                    __('There is already an attribute with the code "%1" for another kind of value.', $code)
                );
            }
            $output = ['attribute_code' => $code, 'created' => $existing === null ? 1 : 0];
            if ($simulate) {
                return $this->simulated((string)($existing === null
                    ? __('Create the attribute "%1" (%2) in %3 attribute sets', $label, $code, count($setIds))
                    : __('The attribute "%1" already exists.', $code)), $output);
            }
            if ($existing === null) {
                $this->attributeCreator->create($code, $label, [
                    'frontend_input' => $input,
                    'is_global' => $scope,
                    'is_visible_on_front' => (int)$this->boolConfig($config, 'show_on_product_page'),
                ], $options);
            }
            $added = $this->attributeCreator->assign($code, $setIds);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The attribute could not be created: %1', $e->getMessage()), $e);
        }
        return $existing === null || $added > 0
            ? ActionResult::success($output)
            : ActionResult::skipped((string)__('The attribute "%1" already exists.', $code));
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function getInputTypes(): array
    {
        return [
            ['value' => 'text', 'label' => (string)__('Text')],
            ['value' => 'textarea', 'label' => (string)__('Long text')],
            ['value' => 'boolean', 'label' => (string)__('Yes or no')],
            ['value' => 'select', 'label' => (string)__('One option from a list')],
            ['value' => 'multiselect', 'label' => (string)__('Several options from a list')],
            ['value' => 'date', 'label' => (string)__('Date')],
            ['value' => 'price', 'label' => (string)__('Price')],
        ];
    }

    /**
     * @throws LocalizedException
     */
    private function buildCode(?string $code, string $label): string
    {
        if ($code === null) {
            $code = substr(
                trim(str_replace('-', '_', (string)$this->translitUrl->filter($label)), '_'),
                0,
                self::MAX_CODE_LENGTH
            );
            if ($code === '') {
                throw new LocalizedException(
                    __('No attribute code can be made from the name "%1". Enter one.', $label)
                );
            }
            $code = preg_match('/^[a-z]/', $code) ? $code : 'attr_' . $code;
        }
        if (!preg_match('/^[a-z][a-z0-9_]{0,' . (self::MAX_CODE_LENGTH - 1) . '}$/', $code)) {
            throw new LocalizedException(__(
                '"%1" can\'t be an attribute code. Use small letters, digits and underscores, starting with a letter.',
                $code
            ));
        }
        return $code;
    }

    /**
     * @param array<string, mixed> $config
     * @return int[]
     * @throws LocalizedException
     */
    private function getAttributeSetIds(array $config): array
    {
        $known = array_column($this->attributeSets->all(), 'value');
        $chosen = $this->splitList($config, 'attribute_set_ids');
        $unknown = array_diff($chosen, $known);
        if ($unknown !== []) {
            throw new LocalizedException(
                __('The attribute set with the ID %1 no longer exists.', implode(', ', $unknown))
            );
        }
        return array_map('intval', $chosen ?: $known);
    }

    /**
     * @param array<string, mixed> $config
     * @return string[]
     */
    private function splitList(array $config, string $key): array
    {
        $pieces = array_map('trim', explode(',', (string)$this->stringConfig($config, $key)));
        return array_values(array_unique(array_filter($pieces, static fn (string $piece): bool => $piece !== '')));
    }
}
