<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Flow;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Variable\ItemList;

/**
 * Base of the actions that only work with the values of the run. They change
 * nothing in the shop, so a test does exactly what a real run does and later
 * steps see real results.
 */
abstract class AbstractFlowAction extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    DescribesOutputInterface
{
    public function getGroup(): string
    {
        return (string) __('Flow');
    }

    public function getOutputFields(): array
    {
        return [];
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $result = $this->execute($ctx, $config);
        return $result->isFailure()
            ? $result
            : $this->simulated($this->describe($result->getOutput()), $result->getOutput());
    }

    /**
     * What a test shows for this step
     *
     * @param array<string, mixed> $output
     */
    abstract protected function describe(array $output): string;

    /**
     * The list a setting points to, e.g. "trigger.items"
     *
     * @param array<string, mixed> $config
     * @return array<int, mixed>|ActionResult a failure when nothing or something else was chosen
     */
    protected function getList(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $path = $this->stringConfig($config, 'list');
        if ($path === null) {
            return ActionResult::failure((string) __('Choose a list.'));
        }
        $value = $ctx->resolvePath($path);
        return $value === null || $value === ''
            ? []
            : ItemList::from($value) ?? ActionResult::failure((string) __('"%1" is not a list.', $path));
    }
}
