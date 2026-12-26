<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Api\Data\ProductLinkInterface;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductLinkManagementInterface;
use Magento\Catalog\Api\ProductLinkRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;

/**
 * product.set_product_links — adds, removes or replaces the related products,
 * cross-sells or up-sells of a product. SKUs that don't exist are left out and
 * reported, so one typo doesn't stop the others.
 */
class SetProductLinks extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MODE_ADD = 'add';
    private const MODE_REMOVE = 'remove';
    private const MODE_REPLACE = 'replace';

    private const LINK_TYPES = ['related', 'crosssell', 'upsell'];

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductLinkManagementInterface $linkManagement,
        private readonly ProductLinkRepositoryInterface $linkRepository,
        private readonly ProductLinkInterfaceFactory $linkFactory,
        private readonly ProductWriter $productWriter
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_product_links';
    }

    public function getLabel(): string
    {
        return (string)__('Set Related Products');
    }

    public function getDescription(): string
    {
        return (string)__('Changes the related products, up-sells or cross-sells of a product.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'link_type',
                'label' => (string)__('Kind'),
                'type' => 'select',
                'required' => true,
                'default' => 'related',
                'options' => [
                    ['value' => 'related', 'label' => (string)__('Related Products')],
                    ['value' => 'crosssell', 'label' => (string)__('Cross-sells')],
                    ['value' => 'upsell', 'label' => (string)__('Up-sells')],
                ],
            ],
            [
                'name' => 'mode',
                'label' => (string)__('What to do'),
                'type' => 'select',
                'required' => false,
                'default' => self::MODE_ADD,
                'options' => [
                    ['value' => self::MODE_ADD, 'label' => (string)__('Add these products')],
                    ['value' => self::MODE_REMOVE, 'label' => (string)__('Remove these products')],
                    ['value' => self::MODE_REPLACE, 'label' => (string)__('Replace all with these products')],
                ],
            ],
            [
                'name' => 'skus',
                'label' => (string)__('SKUs'),
                'type' => 'tags',
                'required' => true,
                'help' => (string)__('SKUs that don\'t exist are left out and shown in the run.'),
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
            'linked_skus' => (string)__('SKUs that are linked now'),
            'warnings' => (string)__('SKUs that were left out'),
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
        $linkType = $this->stringConfig($config, 'link_type');
        if ($linkType === null) {
            return $this->missingConfig('link_type');
        }
        if (!in_array($linkType, self::LINK_TYPES, true)) {
            return ActionResult::failure(
                (string)__('"%1" is not possible here. Use related, crosssell or upsell.', $linkType)
            );
        }
        $mode = (string)$this->stringConfig($config, 'mode', self::MODE_ADD);
        if (!in_array($mode, [self::MODE_ADD, self::MODE_REMOVE, self::MODE_REPLACE], true)) {
            return ActionResult::failure((string)__('"%1" is not possible here. Use add, remove or replace.', $mode));
        }
        $chosen = $this->parseSkus($config['skus'] ?? '');
        if ($chosen === []) {
            return $this->missingConfig('skus');
        }
        try {
            $product = $this->productTarget->resolve($config, $ctx);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $sku = (string)$product->getSku();
        $current = [];
        foreach ($this->linkManagement->getLinkedItemsByType($sku, $linkType) as $link) {
            $current[strtolower((string)$link->getLinkedProductSku())] = $link;
        }
        $warnings = [];
        $found = $mode === self::MODE_REMOVE ? $chosen : $this->findSkus($chosen, $sku, $warnings);
        if ($mode === self::MODE_REPLACE && $found === []) {
            return ActionResult::failure((string)__('None of these products exist: %1', implode(', ', $chosen)));
        }
        $add = $mode === self::MODE_REMOVE ? [] : array_diff_key($found, $current);
        $remove = match ($mode) {
            self::MODE_ADD => [],
            self::MODE_REMOVE => array_intersect_key($current, $found),
            self::MODE_REPLACE => array_diff_key($current, $found),
        };
        $output = [
            'sku' => $sku,
            'link_type' => $linkType,
            'mode' => $mode,
            'linked_skus' => [
                ...array_map(
                    static fn (ProductLinkInterface $link): string => (string)$link->getLinkedProductSku(),
                    array_values(array_diff_key($current, $remove))
                ),
                ...array_values($add),
            ],
            'warnings' => $warnings,
        ];
        if ($simulate) {
            return $this->simulated((string)__(
                'Change the links (%1) of product %2 to: %3',
                $linkType,
                $sku,
                implode(', ', $output['linked_skus']) ?: __('none')
            ), $output);
        }
        if ($add === [] && $remove === [] && $warnings === []) {
            return ActionResult::skipped((string)__('The links of product %1 are already right.', $sku));
        }
        try {
            foreach ($remove as $link) {
                $this->linkRepository->delete($link);
            }
            $position = count($current);
            foreach ($add as $linkedSku) {
                $link = $this->linkFactory->create();
                $link->setSku($sku);
                $link->setLinkType($linkType);
                $link->setLinkedProductSku($linkedSku);
                $link->setPosition(++$position);
                $this->linkRepository->save($link);
            }
            $this->productWriter->refresh([$product]);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The links could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @param array<string, string> $skus
     * @param string[] $warnings filled with what was left out
     * @return array<string, string>
     */
    private function findSkus(array $skus, string $ownSku, array &$warnings): array
    {
        $found = [];
        foreach ($skus as $key => $sku) {
            if ($key === strtolower($ownSku)) {
                $warnings[] = (string)__('%1 is the product itself', $sku);
                continue;
            }
            try {
                $found[$key] = (string)$this->productRepository->get($sku)->getSku();
            } catch (NoSuchEntityException $e) {
                $warnings[] = (string)__('%1 does not exist', $sku);
            }
        }
        return $found;
    }

    /**
     * @return array<string, string> lower-case SKU => SKU as entered
     */
    private function parseSkus(mixed $value): array
    {
        $skus = [];
        foreach (is_array($value) ? $value : explode(',', (string)$value) as $sku) {
            $sku = trim((string)$sku);
            if ($sku !== '') {
                $skus[strtolower($sku)] = $sku;
            }
        }
        return $skus;
    }
}
