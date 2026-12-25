<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Hydrator;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\ObjectManagerInterface;
use MageOS\Workflows\Api\RecentEntityProviderInterface;

/**
 * Loads a record type from its Magento collection, for runs and for the list
 * of recent records to test with. Configured per type in di.xml.
 */
class CollectionRecordSource implements EntityHydratorInterface, RecentEntityProviderInterface
{
    /**
     * @param DataObjectFactory $dataObjectFactory
     * @param ObjectManagerInterface $objectManager for the collection, whose class is DI data
     * @param string $entityType
     * @param class-string $collectionClass
     * @param string $idField
     * @param string $labelField shown in the list of recent records
     */
    public function __construct(
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly ObjectManagerInterface $objectManager,
        private readonly string $entityType,
        private readonly string $collectionClass,
        private readonly string $idField,
        private readonly string $labelField
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $collection = $this->createCollection()->addFieldToFilter($this->idField, (string) $entityId);
        foreach ($collection as $record) {
            // Objects are Magento internals and can't be stored with a run
            $data = array_filter($record->getData(), static fn (mixed $value): bool => !is_object($value));
            return $this->dataObjectFactory->create(['data' => ['entity_id' => $entityId] + $data]);
        }
        return null;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getRecent(int $limit): array
    {
        $collection = $this->createCollection()->setOrder($this->idField, 'DESC')->setPageSize($limit);
        $recent = [];
        foreach ($collection as $record) {
            $recent[] = [
                'id' => (int) $record->getData($this->idField),
                'label' => (string) $record->getData($this->labelField),
            ];
        }
        return $recent;
    }

    /**
     * @return \Magento\Framework\Data\Collection\AbstractDb
     */
    private function createCollection()
    {
        $collection = $this->objectManager->create($this->collectionClass);
        // EAV records (a category) load no values unless asked to
        return method_exists($collection, 'addAttributeToSelect')
            ? $collection->addAttributeToSelect('*')
            : $collection;
    }
}
