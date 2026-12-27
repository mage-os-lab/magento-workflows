<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Model\Search;

use Magento\Cms\Api\Data\BlockInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\System\Store as StoreOptions;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class CmsBlockSource extends RecordSource
{
    public function __construct(
        private readonly MetadataPool $metadataPool,
        private readonly StoreOptions $storeOptions
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('CMS Blocks');
    }

    public function getDescription(): string
    {
        return (string) __('Finds content blocks, for example those that are switched off.');
    }

    public function getRecordType(): string
    {
        return 'cms_block';
    }

    public function getTable(): string
    {
        return 'cms_block';
    }

    public function getIdColumn(): string
    {
        return 'block_id';
    }

    public function getAclResource(): string
    {
        return 'Magento_Cms::block';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id', 'all' => true];
    }

    public function getFields(): array
    {
        // Adobe Commerce links the store views to "row_id"
        $link = (string) $this->metadataPool->getMetadata(BlockInterface::class)->getLinkField();
        return [
            'title' => Field::text((string) __('Title'), 'main.title'),
            'identifier' => Field::text((string) __('Identifier'), 'main.identifier'),
            'is_active' => Field::boolean((string) __('Enabled'), 'main.is_active'),
            'content' => Field::text((string) __('Content'), 'main.content')->onlySearch(),
            'created_at' => Field::date((string) __('Created'), 'main.creation_time'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.update_time'),
            'store_id' => Field::related(
                (string) __('Store View'),
                'main.' . $link,
                'cms_block_store',
                $link,
                'store_id',
                fn (): array => $this->storeOptions->getStoreValuesForForm(false, true)
            ),
        ];
    }
}
