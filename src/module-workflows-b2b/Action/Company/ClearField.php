<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;

/**
 * company.clear_field: empties one field of a company
 */
class ClearField extends AbstractFieldAction
{
    public function getCode(): string
    {
        return 'company.clear_field';
    }

    public function getLabel(): string
    {
        return (string) __('Clear Company Field');
    }

    public function getDescription(): string
    {
        return (string) __('Empties one field of a company, for example its payment terms.');
    }

    public function getConfigForm(): array
    {
        return [
            $this->getFieldChoice(array_diff_key($this->companyFields->getFields(), [CompanyInterface::NAME => true])),
        ];
    }

    public function getOutputFields(): array
    {
        return ['previous_value' => (string) __('Previous value')];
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
        $field = $this->stringConfig($config, 'field');

        return $field === null ? $this->missingConfig('field') : $this->change($ctx, $field, null, $simulate);
    }
}
