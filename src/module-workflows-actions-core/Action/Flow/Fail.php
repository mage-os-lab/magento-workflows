<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Flow;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\EndsRunInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * flow.fail: ends the run and marks it as failed, with the merchant's reason
 */
class Fail extends AbstractFlowAction implements
    EndsRunInterface,
    ConfigFieldTypesInterface
{
    public function getCode(): string
    {
        return 'flow.fail';
    }

    public function getLabel(): string
    {
        return (string) __('Fail This Run');
    }

    public function getDescription(): string
    {
        return (string) __('Ends the run and marks it as failed, with your reason.');
    }

    public function getConfigForm(): array
    {
        return [
            ['name' => 'message', 'label' => (string) __('Reason'), 'type' => 'textarea', 'required' => true,
                'help' => (string) __('Shown in the run history. No further step runs.')],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['message' => self::MESSAGE];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return ActionResult::failure(
            $this->stringConfig($config, 'message') ?? (string) __('The workflow ended this run.')
        );
    }

    protected function describe(array $output): string
    {
        return '';
    }
}
