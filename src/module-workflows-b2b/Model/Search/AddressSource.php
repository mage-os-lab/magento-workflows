<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model\Search;

use MageOS\B2BCompany\Api\Data\CompanyAddressInterface;
use MageOS\Workflows\Model\Option\DirectoryOptions;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsB2b\Model\CompanyOptions;

class AddressSource extends RecordSource
{
    public function __construct(
        private readonly CompanyOptions $options,
        private readonly DirectoryOptions $directory
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Company Addresses');
    }

    public function getDescription(): string
    {
        return (string) __('Finds addresses of companies, for example all in one country.');
    }

    public function getRecordType(): string
    {
        return 'company_address';
    }

    public function getTable(): string
    {
        return 'company_address';
    }

    public function getIdColumn(): string
    {
        return 'address_id';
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
            'type' => Field::select((string) __('Kind of Address'), 'main.type', static fn (): array => [
                ['value' => CompanyAddressInterface::TYPE_LEGAL, 'label' => __('Legal')],
                ['value' => CompanyAddressInterface::TYPE_BILLING, 'label' => __('Billing')],
                ['value' => CompanyAddressInterface::TYPE_SHIPPING, 'label' => __('Shipping')],
            ]),
            'street' => Field::text((string) __('Street'), 'main.street'),
            'postcode' => Field::text((string) __('Postcode'), 'main.postcode'),
            'city' => Field::text((string) __('City'), 'main.city'),
            'region' => Field::text((string) __('State or Province'), 'main.region'),
            'country_id' => Field::select(
                (string) __('Country'),
                'main.country_id',
                $this->directory->getCountries(...)
            ),
            'telephone' => Field::text((string) __('Phone'), 'main.telephone'),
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
        return ['company' => ['company', 'company.entity_id = main.company_id']];
    }
}
