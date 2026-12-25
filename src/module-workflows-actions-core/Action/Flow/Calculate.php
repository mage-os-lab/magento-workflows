<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Flow;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * flow.calculate: sums, percentages and dates, without any code
 */
class Calculate extends AbstractFlowAction implements ConfigFieldTypesInterface
{
    public function __construct(
        private readonly Expression $expression,
        private readonly Decimal $decimal,
        private readonly ShopFormats $shopFormats
    ) {
    }

    public function getCode(): string
    {
        return 'flow.calculate';
    }

    public function getLabel(): string
    {
        return (string) __('Calculate a Value');
    }

    public function getDescription(): string
    {
        return (string) __('Works out a number or date that the next steps can use.');
    }

    public function getConfigFieldTypes(): array
    {
        return ['expression' => self::EXPRESSION];
    }

    public function getConfigForm(): array
    {
        return [
            ['name' => 'expression', 'label' => (string) __('Calculation'), 'type' => 'textarea', 'required' => true,
                'placeholder' => '200 * 10%',
                'help' => (string) __(
                    'Use + - * / and brackets, percentages like 10%, or round(), min(), max(), if(), '
                    . 'days_between(), add_days() and today().'
                )],
            ['name' => 'decimals', 'label' => (string) __('Decimals'), 'type' => 'integer', 'required' => false,
                'help' => (string) __('Use 2 for prices. Leave it empty to keep the exact result.')],
        ];
    }

    public function getOutputFields(): array
    {
        return ['value' => (string) __('Result')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $expression = $this->stringConfig($config, 'expression');
        if ($expression === null) {
            return $this->missingConfig('expression');
        }
        try {
            $value = $this->expression->calculate($expression, $this->shopFormats->get($ctx->getStoreId()));
        } catch (\InvalidArgumentException $e) {
            return ActionResult::failure($e->getMessage());
        }
        $decimals = $this->intConfig($config, 'decimals');
        if ($decimals !== null && $this->decimal->isNumber($value)) {
            $value = $this->decimal->format($value, $decimals);
        }
        return ActionResult::success(['value' => $value]);
    }

    protected function describe(array $output): string
    {
        return (string) __('The result is %1', $output['value']);
    }
}
