<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model\Search;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Model\CompanyFields;
use MageOS\WorkflowsB2b\Model\CompanyOptions;

class CompanySource extends RecordSource
{
    public function __construct(
        private readonly CompanyOptions $options,
        private readonly CompanyFields $companyFields
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Companies');
    }

    public function getDescription(): string
    {
        return (string) __('Finds companies, for example those that wait for your approval.');
    }

    public function getRecordType(): string
    {
        return CompanyData::ENTITY_TYPE;
    }

    public function getTable(): string
    {
        return 'company';
    }

    public function getAclResource(): string
    {
        return 'MageOS_B2BCompany::company_manage';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_id', 'all' => true];
    }

    public function getFields(): array
    {
        return [
            'name' => Field::text((string) __('Company Name'), 'main.name'),
            'email' => Field::text((string) __('Company Email'), 'main.email'),
            'status' => Field::select(
                (string) __('Status'),
                StatusSql::name('main.status', CompanyData::STATUSES),
                $this->options->getStatuses(...)
            ),
            'payment_terms' => Field::text((string) __('Payment Terms'), 'main.payment_terms'),
            'customer_group_id' => Field::select(
                (string) __('Customer Group'),
                'main.customer_group_id',
                $this->options->getCustomerGroups(...)
            )->onlySearch(),
            'customer_group' => Field::text((string) __('Customer Group'), 'customer_group.customer_group_code')
                ->onlyResult(),
            // A company without a website belongs to all of them
            'website_id' => Field::select(
                (string) __('Website'),
                'COALESCE(main.website_id, 0)',
                $this->options->getWebsites(...)
            ),
            'created_at' => Field::date((string) __('Created'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'members_count' => Field::number(
                (string) __('Number of Active Members'),
                $this->companyFields->getMembersCountSql()
            ),
            'member_customer_id' => Field::related(
                (string) __('Customer ID of a Member'),
                'main.entity_id',
                'company_member',
                'company_id',
                'customer_id'
            ),
        ] + $this->companyFields->getExtraSearchFields();
    }

    public function getJoins(): array
    {
        return ['customer_group' => ['customer_group', 'customer_group.customer_group_id = main.customer_group_id']];
    }
}
