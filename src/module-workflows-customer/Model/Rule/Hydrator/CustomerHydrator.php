<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Rule\Hydrator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;

/**
 * Loads a customer with custom and extension attributes, and with what other packages add through
 * AggregateProviderPool, such as the number of orders
 */
class CustomerHydrator implements EntityHydratorInterface
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly EntityDataConverter $dataConverter,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly AggregateProviderPool $aggregateProviderPool
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        try {
            $customer = $this->customerRepository->getById($entityId);
        } catch (NoSuchEntityException | LocalizedException) {
            return null;
        }

        $data = array_merge(
            $this->dataConverter->toFlatArray($customer, CustomerInterface::class),
            $this->aggregateProviderPool->getAggregates(HydrationProviderInterface::TYPE_CUSTOMER, $entityId)
        );

        return $this->dataObjectFactory->create(['data' => $data]);
    }
}
