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

/**
 * flow.count: how many entries a list has
 */
class Count extends AbstractFlowAction
{
    public function getCode(): string
    {
        return 'flow.count';
    }

    public function getLabel(): string
    {
        return (string) __('Count');
    }

    public function getDescription(): string
    {
        return (string) __('Counts what is in a list, for example the orders found.');
    }

    public function getConfigForm(): array
    {
        return [
            ['name' => 'list', 'label' => (string) __('List'), 'type' => 'variable', 'accepts' => 'list',
                'required' => true],
        ];
    }

    public function getOutputFields(): array
    {
        return ['count' => (string) __('Number of entries')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $list = $this->getList($ctx, $config);
        return $list instanceof ActionResult ? $list : ActionResult::success(['count' => count($list)]);
    }

    protected function describe(array $output): string
    {
        return (string) ($output['count'] === 1
            ? __('The list has 1 entry')
            : __('The list has %1 entries', $output['count']));
    }
}
