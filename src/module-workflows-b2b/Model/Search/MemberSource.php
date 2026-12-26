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
use MageOS\WorkflowsB2b\Model\CompanyOptions;

class MemberSource extends RecordSource
{
    public function __construct(
        private readonly CompanyOptions $options
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Company Members');
    }

    public function getDescription(): string
    {
        return (string) __('Finds the people of a company who may order.');
    }

    public function getRecordType(): string
    {
        return 'company_member';
    }

    public function getTable(): string
    {
        return 'company_member';
    }

    public function getIdColumn(): string
    {
        return 'member_id';
    }

    public function getAclResource(): string
    {
        return 'MageOS_B2BCompany::members';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_id', 'all' => true];
    }

    public function getFields(): array
    {
        return [
            // Somebody who hasn't accepted the invitation has no account yet
            'email' => Field::text((string) __('Email'), 'COALESCE(customer.email, main.invite_email)'),
            'firstname' => Field::text((string) __('First Name'), 'customer.firstname'),
            'lastname' => Field::text((string) __('Last Name'), 'customer.lastname'),
            'role' => Field::select((string) __('Role'), 'main.role_code', $this->options->getRoles(...)),
            'status' => Field::select(
                (string) __('Status'),
                StatusSql::name('main.status', CompanyData::MEMBER_STATUSES),
                $this->options->getMemberStatuses(...)
            ),
            'job_title' => Field::text((string) __('Job Title'), 'main.job_title'),
            'invited_at' => Field::date((string) __('Invited At'), 'main.invited_at'),
            'customer_id' => Field::number((string) __('Customer ID'), 'main.customer_id'),
            'company_id' => Field::number((string) __('Company ID'), 'main.company_id'),
            'company_name' => Field::text((string) __('Company Name'), 'company.name'),
            'website_id' => Field::select(
                (string) __('Website of the Company'),
                'COALESCE(company.website_id, 0)',
                $this->options->getWebsites(...)
            ),
        ];
    }

    public function getJoins(): array
    {
        return [
            'customer' => ['customer_entity', 'customer.entity_id = main.customer_id'],
            'company' => ['company', 'company.entity_id = main.company_id'],
        ];
    }
}
