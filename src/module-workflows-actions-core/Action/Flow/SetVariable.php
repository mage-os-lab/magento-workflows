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

/**
 * flow.set_variable: keeps a value for later steps, as {{ steps.<key>.value }}
 * and {{ steps.<key>.<name> }}. Changes nothing outside the run.
 * (delay and stop are step TYPES handled by the executor, not actions.)
 */
class SetVariable extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    DescribesOutputInterface
{
    private const NAME_PATTERN = '/^[a-zA-Z0-9_]+$/';

    public function getCode(): string
    {
        return 'flow.set_variable';
    }

    public function getLabel(): string
    {
        return (string)__('Save a Value for Later Steps');
    }

    public function getDescription(): string
    {
        return (string)__('Keeps a text or number so the next steps can use it. Nothing in your shop changes.');
    }

    public function getGroup(): string
    {
        return (string)__('Flow');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'name',
                'label' => (string)__('Name'),
                'type' => 'text',
                'required' => true,
                'placeholder' => 'discount_text',
                'help' => (string)__('Letters without accents, digits and underscores, no spaces.'),
            ],
            [
                'name' => 'value',
                'label' => (string)__('Value'),
                'type' => 'text',
                'required' => true,
                'help' => (string)__('Text, variables or both.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return ['value' => (string)__('Saved value')];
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
        $name = $this->stringConfig($config, 'name');
        if ($name === null) {
            return $this->missingConfig('name');
        }
        if (!preg_match(self::NAME_PATTERN, $name)) {
            return ActionResult::failure((string)__(
                '"%1" can\'t be used as a name. Use letters without accents, digits and underscores only.',
                $name
            ));
        }
        $value = $config['value'] ?? null;
        $output = ['value' => $value, $name => $value];
        return $simulate
            ? $this->simulated((string)__('Save "%1" as "%2"', is_scalar($value) ? $value : '', $name), $output)
            : ActionResult::success($output);
    }
}
