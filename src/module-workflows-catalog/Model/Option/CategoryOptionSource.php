<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Option;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * Categories by name, with the way to them: "Gear / Bags". Reads plain rows
 * instead of category objects, because shops have thousands of them.
 */
class CategoryOptionSource extends AbstractOptionSource
{
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    public function getCode(): string
    {
        return 'categories';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId(0)->joinAttribute('name', 'catalog_category/name', 'entity_id', null, 'left', 0);
        $select = $collection->getSelect()->where('level > 0')->reset(Select::ORDER)->order('path');
        $rows = array_column($collection->getConnection()->fetchAll($select), null, 'entity_id');

        $roots = array_filter($rows, static fn (array $row): bool => (int)$row['level'] === 1);
        $options = [];
        foreach ($rows as $id => $row) {
            $names = [];
            foreach (explode('/', (string)$row['path']) as $ancestorId) {
                // The root is only worth naming when there are several
                if (isset($rows[$ancestorId]) && (count($roots) > 1
                    || !isset($roots[$ancestorId]) || (int)$ancestorId === (int)$id)
                ) {
                    $names[] = (string)$rows[$ancestorId]['name'];
                }
            }
            $options[] = ['value' => (string)$id, 'label' => implode(' / ', $names)];
        }
        usort($options, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        return $options;
    }
}
