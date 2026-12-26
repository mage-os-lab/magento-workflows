<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCatalog\Model\Lookup;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/** Offer real parent and child pairs, with the same IDs a variant event sends. */
class VariantRecords extends AbstractTriggerRecords
{
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly MetadataPool $metadataPool
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    public function getRecordType(): string
    {
        return Product::ENTITY;
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getSelect(): Select
    {
        $product = $this->resourceConnection->getTableName('catalog_product_entity');
        $field = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        return $this->getConnection()->select()
            ->from(['main' => $product], ['entity_id'])
            ->join(
                ['link' => $this->resourceConnection->getTableName('catalog_product_super_link')],
                'main.' . $field . ' = link.parent_id',
                []
            )
            ->join(
                ['variant' => $product],
                'variant.entity_id = link.product_id AND variant.required_options = 0',
                ['variant_id' => 'entity_id', 'variant_sku' => 'sku']
            )
            ->order('link.link_id DESC');
    }

    /**
     * @inheritDoc
     */
    protected function getSearchFields(): array
    {
        return ['variant.sku'];
    }

    /**
     * @inheritDoc
     */
    protected function getHint(array $row): string
    {
        return (string) __('Variant %1', $row['variant_sku']);
    }

    /**
     * @inheritDoc
     */
    protected function getPayload(array $row): array
    {
        return ['variant_id' => (int) $row['variant_id'], 'variant_sku' => (string) $row['variant_sku']];
    }
}
