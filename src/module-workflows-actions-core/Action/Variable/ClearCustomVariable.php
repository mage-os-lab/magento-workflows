<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Variable;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * variable.clear — empties one of Magento's custom variables. The variable
 * itself stays.
 */
class ClearCustomVariable extends AbstractVariableAction
{
    public function getCode(): string
    {
        return 'variable.clear';
    }

    public function getLabel(): string
    {
        return (string)__('Clear Custom Variable');
    }

    public function getDescription(): string
    {
        return (string)__('Empties a custom variable. A single store view goes back to the value for all of them.');
    }

    public function getConfigForm(): array
    {
        return [$this->getVariableField(), $this->storeScope->getField('0')];
    }

    public function getOutputFields(): array
    {
        return [
            'code' => (string)__('Code of the variable'),
            'previous_value' => (string)__('Value before the change'),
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
        $code = $this->stringConfig($config, 'code');
        if ($code === null) {
            return $this->missingConfig('code');
        }
        try {
            $storeId = $this->storeScope->resolve($config, $ctx, '0');
            $variable = $this->variables->get($code, $storeId);
            $storeIds = $this->variables->getStoresWithValue($code, $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        if ($storeIds === []) {
            return ActionResult::skipped((string)__('"%1" is already empty there.', $code));
        }
        $output = ['code' => $code, 'previous_value' => (string)$variable->getData('plain_value')];
        if ($simulate) {
            return $this->simulated((string)__('Clear the custom variable "%1"', $code), $output);
        }
        try {
            $this->variables->clear($code, $storeIds);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The custom variable could not be cleared: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }
}
