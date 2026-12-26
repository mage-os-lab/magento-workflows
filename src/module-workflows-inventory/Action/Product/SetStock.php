<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Action\Product;

use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsInventory\Model\DefaultStock;
use MageOS\WorkflowsInventory\Model\SourceStock;
use MageOS\WorkflowsInventory\Model\StockChangeOrigin;

/**
 * product.set_stock — quantity and stock status of a product, in the default
 * source or in another one of Magento's inventory sources.
 */
class SetStock extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MAX_QTY = 99999999;

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly DefaultStock $defaultStock,
        private readonly SourceStock $sourceStock,
        private readonly StockChangeOrigin $stockChangeOrigin,
        private readonly AdminScope $adminScope
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_stock';
    }

    public function getLabel(): string
    {
        return (string)__('Set Product Stock');
    }

    public function getDescription(): string
    {
        return (string)__('Changes the quantity or the stock status of a product.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            $this->productTarget->getField(),
            [
                'name' => 'qty',
                'label' => (string)__('New quantity'),
                'type' => 'text',
                'kind' => 'number',
                'required' => false,
                'help' => (string)__('Leave empty to change only the stock status.'),
                'step_title' => (string)__('Set Stock to %1'),
            ],
            [
                'name' => 'is_in_stock',
                'label' => (string)__('Stock status'),
                'type' => 'select',
                'required' => false,
                'default' => '',
                'options' => [
                    ['value' => '', 'label' => (string)__('What fits the quantity')],
                    [
                        'value' => '1',
                        'label' => (string)__('In stock'),
                        'step_title' => (string)__('Mark Product as In Stock'),
                    ],
                    [
                        'value' => '0',
                        'label' => (string)__('Out of stock'),
                        'step_title' => (string)__('Mark Product as Out of Stock'),
                    ],
                ],
            ],
            [
                'name' => 'source_code',
                'label' => (string)__('Inventory source'),
                'type' => 'select',
                'required' => false,
                'options_search' => ['source' => 'stock_sources', 'min_chars' => 0],
                'help' => (string)__('Leave empty for the default source.'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return array_fill_keys([ProductTarget::FIELD, 'qty', 'source_code'], self::OPTIONAL);
    }

    public function getOutputFields(): array
    {
        return [
            'sku' => (string)__('Product SKU'),
            'qty' => (string)__('New quantity'),
            'previous_qty' => (string)__('Quantity before the change'),
            'is_in_stock' => (string)__('Whether it is in stock now'),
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
        $qty = $this->stringConfig($config, 'qty');
        $status = ($config['is_in_stock'] ?? '') === '' ? null : $this->boolConfig($config, 'is_in_stock');
        if ($qty === null && $status === null) {
            return ActionResult::failure((string)__('Enter a quantity or choose a stock status.'));
        }
        if ($qty !== null && (!is_numeric($qty) || (float)$qty < 0)) {
            return ActionResult::failure((string)__('"%1" is not a quantity. Use a number like 5 or 2.5.', $qty));
        }
        if ((float)$qty > self::MAX_QTY) {
            return ActionResult::failure((string)__('The quantity can\'t be higher than %1.', self::MAX_QTY));
        }
        try {
            $product = $this->productTarget->resolve($config, $ctx);
            $this->checkType($product, $qty);
            $change = fn () => $this->change(
                $product,
                $this->getSource($config),
                $qty === null ? null : (float)$qty,
                $status,
                $simulate
            );
            return $this->adminScope->run($change);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * @throws LocalizedException
     */
    private function change(Product $product, ?string $source, ?float $qty, ?bool $status, bool $simulate): ActionResult
    {
        $sku = (string)$product->getSku();
        if ($source !== null) {
            $before = $this->sourceStock->get($sku, $source);
            if ($before === null && $qty === null) {
                throw new LocalizedException(
                    __('Product %1 is not kept in the source "%2". Enter a quantity to add it.', $sku, $source)
                );
            }
            $newQty = $qty ?? $before['qty'];
            $newStatus = $status ?? $newQty > 0;
        } else {
            $before = $this->defaultStock->get($product);
            $newQty = $qty ?? $before['qty'];
            $isAvailable = $this->defaultStock->isAvailable($product, $newQty);
            if ($status && !$isAvailable) {
                // Magento would silently save it as out of stock
                throw new LocalizedException(
                    __('Product %1 has a quantity of %2, so it can\'t be in stock. Enter a quantity.', $sku, $newQty)
                );
            }
            $newStatus = $status ?? $isAvailable;
        }
        if ($before === ['qty' => $newQty, 'is_in_stock' => $newStatus]) {
            return ActionResult::skipped((string)__('Product %1 already has this stock.', $sku));
        }

        $output = [
            'sku' => $sku,
            'qty' => $newQty,
            'previous_qty' => $before['qty'] ?? 0.0,
            'is_in_stock' => $newStatus,
            'source_code' => $source ?? '',
        ];
        if ($simulate) {
            return $this->simulated((string)__(
                'Set the stock of product %1 from %2 to %3 (%4)',
                $sku,
                $output['previous_qty'],
                $newQty,
                $newStatus ? __('in stock') : __('out of stock')
            ), $output);
        }
        try {
            $this->stockChangeOrigin->remember((int)$product->getId());
            if ($source !== null) {
                $this->sourceStock->save($sku, $source, $newQty, $newStatus);
            } else {
                $this->defaultStock->save($product, $newQty, $newStatus);
            }
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The stock could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }

    /**
     * @throws LocalizedException
     */
    private function checkType(Product $product, ?string $qty): void
    {
        if ($qty !== null && !$this->defaultStock->hasQuantity($product)) {
            throw new LocalizedException(__(
                'Product %1 has no quantity of its own. Set it for the products it consists of.',
                $product->getSku()
            ));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @throws LocalizedException
     */
    private function getSource(array $config): ?string
    {
        $code = $this->stringConfig($config, 'source_code');
        if ($code !== null && !isset($this->sourceStock->getSources()[$code])) {
            throw new LocalizedException(__('There is no inventory source "%1".', $code));
        }
        return $code;
    }
}
