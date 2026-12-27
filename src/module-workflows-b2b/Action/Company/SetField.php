<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\WorkflowsB2b\Model\CompanyFields;
use MageOS\WorkflowsB2b\Model\CompanyOptions;

/**
 * company.set_field: changes one field of a company
 */
class SetField extends AbstractFieldAction
{
    public function __construct(
        CompanyRepositoryInterface $companyRepository,
        CompanyFields $companyFields,
        private readonly CompanyOptions $options
    ) {
        parent::__construct($companyRepository, $companyFields);
    }

    public function getCode(): string
    {
        return 'company.set_field';
    }

    public function getLabel(): string
    {
        return (string) __('Set Company Field');
    }

    public function getDescription(): string
    {
        return (string) __('Changes one field of a company, for example its payment terms or customer group.');
    }

    public function getConfigForm(): array
    {
        $fields = $this->companyFields->getFields();
        $isGroup = [CompanyInterface::CUSTOMER_GROUP_ID];

        return [
            $this->getFieldChoice($fields),
            [
                'name' => 'value',
                'label' => (string) __('New value'),
                'type' => 'text',
                'required' => true,
                'depends' => ['field' => array_values(array_diff(array_keys($fields), $isGroup))],
                'help' => (string) __('Payment terms are a short code, such as net_30.'),
            ],
            [
                'name' => 'customer_group_id',
                'label' => (string) __('Customer group'),
                'type' => 'select',
                'required' => true,
                'options' => $this->options->getCustomerGroups(),
                'depends' => ['field' => $isGroup],
                'help' => (string) __('Only the company gets this group. The accounts of its members keep theirs.'),
            ],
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
        $field = $this->stringConfig($config, 'field');
        if ($field === null) {
            return $this->missingConfig('field');
        }
        $setting = $field === CompanyInterface::CUSTOMER_GROUP_ID ? 'customer_group_id' : 'value';
        $value = $this->stringConfig($config, $setting);

        return $value === null
            ? $this->missingConfig($setting)
            : $this->change($ctx, $field, $value, $simulate);
    }
}
