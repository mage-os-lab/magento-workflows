<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Relation\Resolver;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * Finds the customer account with an email address.
 *
 * Shops can share accounts between websites or not. RelationContext decides that:
 * with a website ID, only accounts of that website count, without one all of them.
 * Accounts are stored in lower case.
 */
abstract class AbstractCustomerByEmail implements RelationInterface
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    public function getTargetEntityType(): string
    {
        return HydrationProviderInterface::TYPE_CUSTOMER;
    }

    public function getCardinality(): string
    {
        return self::CARDINALITY_ONE;
    }

    public function resolveIds(DataObject $source, ?int $websiteId): array
    {
        $email = trim((string) $source->getData('customer_email'));
        if ($email === '') {
            return [];
        }

        $this->searchCriteriaBuilder->addFilter('email', strtolower($email), 'eq');
        if ($websiteId !== null) {
            $this->searchCriteriaBuilder->addFilter('website_id', $websiteId, 'eq');
        }
        $result = $this->customerRepository->getList($this->searchCriteriaBuilder->create());

        $ids = [];
        foreach ($result->getItems() as $customer) {
            $id = (int) $customer->getId();
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }
}
