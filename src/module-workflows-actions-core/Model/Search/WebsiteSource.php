<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Model\Search;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class WebsiteSource extends RecordSource
{
    public function getLabel(): string
    {
        return (string) __('Websites');
    }

    public function getDescription(): string
    {
        return (string) __('Finds the websites of your shop.');
    }

    public function getRecordType(): string
    {
        return 'website';
    }

    public function getTable(): string
    {
        return 'store_website';
    }

    public function getIdColumn(): string
    {
        return 'website_id';
    }

    public function getAclResource(): string
    {
        return 'Magento_Backend::store';
    }

    /**
     * Without the internal website of the admin
     */
    public function getFilter(): ?string
    {
        return 'main.website_id > 0';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_id'];
    }

    public function getFields(): array
    {
        return [
            'website_id' => Field::number((string) __('Website ID'), 'main.website_id'),
            'code' => Field::text((string) __('Code'), 'main.code'),
            'name' => Field::text((string) __('Name'), 'main.name'),
            'is_default' => Field::boolean((string) __('Default'), 'main.is_default'),
            'sort_order' => Field::number((string) __('Sort Order'), 'main.sort_order'),
        ];
    }
}
