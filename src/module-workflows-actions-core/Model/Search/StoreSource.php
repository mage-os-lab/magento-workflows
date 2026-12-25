<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Model\Search;

use Magento\Store\Model\System\Store as StoreOptions;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class StoreSource extends RecordSource
{
    public function __construct(
        private readonly StoreOptions $storeOptions
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Store Views');
    }

    public function getDescription(): string
    {
        return (string) __('Finds the store views of your shop, one per language for example.');
    }

    public function getRecordType(): string
    {
        return 'store';
    }

    public function getTable(): string
    {
        return 'store';
    }

    public function getIdColumn(): string
    {
        return 'store_id';
    }

    public function getAclResource(): string
    {
        return 'Magento_Backend::store';
    }

    /**
     * Without the internal store view of the admin
     */
    public function getFilter(): ?string
    {
        return 'main.store_id > 0';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_id'];
    }

    public function getFields(): array
    {
        return [
            'store_id' => Field::number((string) __('Store View ID'), 'main.store_id'),
            'code' => Field::text((string) __('Code'), 'main.code'),
            'name' => Field::text((string) __('Name'), 'main.name'),
            'is_active' => Field::boolean((string) __('Enabled'), 'main.is_active'),
            'website_id' => Field::select(
                (string) __('Website'),
                'main.website_id',
                fn (): array => $this->storeOptions->getWebsiteValuesForForm()
            ),
            'website_name' => Field::text((string) __('Website Name'), 'website.name'),
            'store_name' => Field::text((string) __('Store Name'), 'store_group.name'),
            'sort_order' => Field::number((string) __('Sort Order'), 'main.sort_order'),
        ];
    }

    public function getJoins(): array
    {
        return [
            'website' => ['store_website', 'website.website_id = main.website_id'],
            'store_group' => ['store_group', 'store_group.group_id = main.group_id'],
        ];
    }
}
