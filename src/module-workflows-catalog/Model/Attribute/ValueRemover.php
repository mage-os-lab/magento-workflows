<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Attribute;

use Magento\Catalog\Model\AbstractModel;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Deletes the stored value of one attribute in one scope. Saving an empty
 * value instead would hide the value for all store views, not bring it back.
 */
class ValueRemover
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly MetadataPool $metadataPool,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param AbstractModel $entity product or category
     * @param string $entityInterface ProductInterface or CategoryInterface
     * @param Attribute $attribute
     * @param int $storeId
     * @return bool false when there was nothing to remove
     */
    public function remove(AbstractModel $entity, string $entityInterface, Attribute $attribute, int $storeId): bool
    {
        $linkField = $this->metadataPool->getMetadata($entityInterface)->getLinkField();
        $where = [
            'attribute_id = ?' => (int)$attribute->getId(),
            $linkField . ' = ?' => (int)$entity->getData($linkField),
        ];
        if (!$this->storeManager->hasSingleStore()) {
            $where['store_id IN (?)'] = $this->storeIdsInScope($attribute, $storeId);
        }
        return $this->resourceConnection->getConnection()->delete($attribute->getBackendTable(), $where) > 0;
    }

    /**
     * @return int[]
     */
    private function storeIdsInScope(Attribute $attribute, int $storeId): array
    {
        if ($storeId === 0 || $attribute->isScopeGlobal()) {
            return [0];
        }
        if (!$attribute->isScopeWebsite()) {
            return [$storeId];
        }
        /** @var Store $store */
        $store = $this->storeManager->getStore($storeId);
        return array_map('intval', $store->getWebsite()->getStoreIds());
    }
}
