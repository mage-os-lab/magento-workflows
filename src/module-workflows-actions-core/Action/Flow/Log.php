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

/**
 * flow.log: writes a text into the run, to see later what the values were
 */
class Log extends AbstractFlowAction implements ConfigFieldTypesInterface
{
    public function getCode(): string
    {
        return 'flow.log';
    }

    public function getLabel(): string
    {
        return (string) __('Write to Run Log');
    }

    public function getDescription(): string
    {
        return (string) __('Notes a text in the details of the run. Handy to check a value.');
    }

    public function getConfigForm(): array
    {
        return [
            ['name' => 'message', 'label' => (string) __('Text'), 'type' => 'textarea', 'required' => true,
                'help' => (string) __('Shown in the details of the run. Handy to check a value.')],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['message' => self::MESSAGE];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        // An empty text is worth logging too: it says that a value was empty
        return ActionResult::success(['message' => (string) ($config['message'] ?? '')]);
    }

    protected function describe(array $output): string
    {
        return (string) __('Write to the log: %1', $output['message']);
    }
}
