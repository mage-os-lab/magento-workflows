<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Product;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;

/**
 * product.set_status — enables or disables a product without saving the whole
 * product.
 */
class SetStatus extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface,
    SummarizesResultInterface
{
    private const STATUS_ENABLED = 'enabled';
    private const STATUS_DISABLED = 'disabled';

    public function __construct(
        private readonly ProductTarget $productTarget,
        private readonly StoreScope $storeScope,
        private readonly ProductWriter $productWriter
    ) {
    }

    public function getCode(): string
    {
        return 'product.set_status';
    }

    public function getLabel(): string
    {
        return (string)__('Enable or Disable Product');
    }

    public function getDescription(): string
    {
        return (string)__('Shows a product in the shop or hides it.');
    }

    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'status',
                'label' => (string)__('Status'),
                'type' => 'select',
                'required' => true,
                'options' => [
                    [
                        'value' => self::STATUS_ENABLED,
                        'label' => (string)__('Enabled'),
                        'step_title' => (string)__('Enable Product'),
                    ],
                    [
                        'value' => self::STATUS_DISABLED,
                        'label' => (string)__('Disabled'),
                        'step_title' => (string)__('Disable Product'),
                    ],
                ],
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
            'status' => (string)__('New status'),
            'previous_status' => (string)__('Previous status'),
        ];
    }

    public function summarizeResult(array $output): string
    {
        return match ($output['status'] ?? null) {
            self::STATUS_ENABLED => (string)__('Product %1 enabled', $output['sku']),
            self::STATUS_DISABLED => (string)__('Product %1 disabled', $output['sku']),
            default => '',
        };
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
        $status = $this->stringConfig($config, 'status');
        if ($status === null) {
            return $this->missingConfig('status');
        }
        if (!in_array($status, [self::STATUS_ENABLED, self::STATUS_DISABLED], true)) {
            return ActionResult::failure((string)__('"%1" is not a status. Use enabled or disabled.', $status));
        }
        try {
            $storeId = $this->storeScope->resolve($config, $ctx);
            $product = $this->productTarget->resolve($config, $ctx, $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        $output = [
            'sku' => (string)$product->getSku(),
            'status' => $status,
            'previous_status' => (int)$product->getData('status') === Status::STATUS_ENABLED
                ? self::STATUS_ENABLED
                : self::STATUS_DISABLED,
            'store_id' => $storeId,
        ];
        // A store view can still get a value of its own that is the same for now
        if ($output['previous_status'] === $status && !$this->storeScope->hasOwnValues($storeId)) {
            return ActionResult::skipped((string)($status === self::STATUS_ENABLED
                ? __('Product %1 is already enabled.', $output['sku'])
                : __('Product %1 is already disabled.', $output['sku'])));
        }
        if ($simulate) {
            return $this->simulated((string)__(
                'Set product %1 to %2 for %3',
                $output['sku'],
                $status,
                $this->storeScope->getName($storeId)
            ), $output);
        }
        try {
            $this->productWriter->write([$product], [
                'status' => $status === self::STATUS_ENABLED ? Status::STATUS_ENABLED : Status::STATUS_DISABLED,
            ], $storeId);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The status could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }
}
