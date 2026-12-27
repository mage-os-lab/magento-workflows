<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model\Search;

use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

/**
 * The places stock is kept at, such as a warehouse or a store
 */
class InventorySource extends RecordSource
{
    public function __construct(
        private readonly ModuleManager $moduleManager
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Inventory Sources');
    }

    public function getDescription(): string
    {
        return (string) __('Finds the places you keep stock at, such as a warehouse.');
    }

    public function getRecordType(): string
    {
        return 'inventory_source';
    }

    public function getTable(): string
    {
        return 'inventory_source';
    }

    public function getIdColumn(): string
    {
        return 'source_code';
    }

    public function getAclResource(): string
    {
        return 'Magento_InventoryApi::source';
    }

    public function isAvailable(): bool
    {
        return $this->moduleManager->isEnabled('Magento_Inventory');
    }

    public function getFields(): array
    {
        return [
            'source_code' => Field::text((string) __('Code'), 'main.source_code'),
            'name' => Field::text((string) __('Name'), 'main.name'),
            'enabled' => Field::boolean((string) __('Enabled'), 'main.enabled'),
            'description' => Field::text((string) __('Description'), 'main.description'),
            'contact_name' => Field::text((string) __('Contact Name'), 'main.contact_name'),
            'email' => Field::text((string) __('Email'), 'main.email'),
            'phone' => Field::text((string) __('Phone'), 'main.phone'),
            'country_id' => Field::text((string) __('Country Code'), 'main.country_id'),
            'region' => Field::text((string) __('State or Province'), 'main.region'),
            'city' => Field::text((string) __('City'), 'main.city'),
            'street' => Field::text((string) __('Street'), 'main.street'),
            'postcode' => Field::text((string) __('Postcode'), 'main.postcode'),
        ];
    }
}
