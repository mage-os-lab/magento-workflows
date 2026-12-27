<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use MageOS\Workflows\Api\RecentEntityProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;

/**
 * The record type "company", for runs and for the list of records to test with
 */
class CompanyRecords implements EntityHydratorInterface, RecentEntityProviderInterface
{
    public function __construct(
        private readonly CompanyData $companyData,
        private readonly DataObjectFactory $dataObjectFactory
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        $company = $this->companyData->getCompany($entityId);

        return $company === null ? null : $this->dataObjectFactory->create(['data' => $company]);
    }

    public function getEntityType(): string
    {
        return CompanyData::ENTITY_TYPE;
    }

    public function getRecent(int $limit): array
    {
        return $this->companyData->getRecent($limit);
    }
}
