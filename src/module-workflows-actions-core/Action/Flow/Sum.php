<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Flow;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Math\Decimal;

/**
 * flow.sum: adds up one field of every entry in a list, such as all order totals
 */
class Sum extends AbstractFlowAction
{
    public function __construct(
        private readonly Decimal $decimal
    ) {
    }

    public function getCode(): string
    {
        return 'flow.sum';
    }

    public function getLabel(): string
    {
        return (string) __('Sum');
    }

    public function getDescription(): string
    {
        return (string) __('Adds up the numbers of a list, for example the totals of all orders found.');
    }

    public function getConfigForm(): array
    {
        return [
            ['name' => 'list', 'label' => (string) __('List'), 'type' => 'variable', 'accepts' => 'list',
                'required' => true],
            ['name' => 'field', 'label' => (string) __('Add up'), 'type' => 'list_field', 'list' => 'list',
                'required' => false,
                'placeholder' => 'grand_total',
                'help' => (string) __('The field to add up. Leave it empty when the list has plain numbers.')],
        ];
    }

    public function getOutputFields(): array
    {
        return ['sum' => (string) __('Sum'), 'count' => (string) __('Number of entries')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $list = $this->getList($ctx, $config);
        if ($list instanceof ActionResult) {
            return $list;
        }
        $field = $this->stringConfig($config, 'field');
        $sum = '0';
        foreach ($list as $position => $entry) {
            if ($field === null && is_array($entry)) {
                return ActionResult::failure((string) __('Choose which field of the entries to add up.'));
            }
            $value = $field === null || !is_array($entry) ? $entry : ($entry[$field] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            if (!$this->decimal->isNumber($value)) {
                return ActionResult::failure((string) __(
                    'Entry %1 of the list has no number to add up.',
                    $position + 1
                ));
            }
            $sum = $this->decimal->add($sum, (string) $value);
        }
        return ActionResult::success(['sum' => $sum, 'count' => count($list)]);
    }

    protected function describe(array $output): string
    {
        return (string) __('The sum is %1', $output['sum']);
    }
}
