<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Variable;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * variable.set — stores a text in one of Magento's custom variables, for
 * emails, pages and blocks.
 */
class SetCustomVariable extends AbstractVariableAction implements ConfigFieldTypesInterface
{
    public function getCode(): string
    {
        return 'variable.set';
    }

    public function getLabel(): string
    {
        return (string)__('Set Custom Variable');
    }

    public function getDescription(): string
    {
        return (string)__('Changes a text that your emails, pages and blocks can show.');
    }

    public function getConfigForm(): array
    {
        return [
            $this->getVariableField(),
            [
                'name' => 'value',
                'label' => (string)__('New value'),
                'type' => 'textarea',
                'required' => true,
                'help' => (string)__('Plain text. HTML tags are shown as text.'),
            ],
            $this->storeScope->getField('0'),
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['value' => self::MESSAGE];
    }

    public function getOutputFields(): array
    {
        return [
            'code' => (string)__('Code of the variable'),
            'value' => (string)__('New value'),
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
        $value = $this->stringConfig($config, 'value');
        if ($code === null || $value === null) {
            return $this->missingConfig($code === null ? 'code' : 'value');
        }
        try {
            $variable = $this->variables->get($code, $this->storeScope->resolve($config, $ctx, '0'));
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        $previous = (string)$variable->getData('plain_value');
        if ($previous === $value && $this->variables->hasOwnValue($variable)) {
            return ActionResult::skipped((string)__('"%1" already has this value.', $code));
        }
        $output = ['code' => $code, 'value' => $value, 'previous_value' => $previous];
        if ($simulate) {
            return $this->simulated((string)__('Set the custom variable "%1" to "%2"', $code, $value), $output);
        }
        try {
            $this->variables->save($variable, $value);
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The custom variable could not be saved: %1', $e->getMessage()), $e);
        }
        return ActionResult::success($output);
    }
}
