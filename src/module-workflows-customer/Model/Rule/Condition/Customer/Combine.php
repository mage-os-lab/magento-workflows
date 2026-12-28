<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer;

use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * Customer condition subtree.
 *
 * Used two ways:
 *  - as the root combine of customer-entity workflows: the validated model IS
 *    the customer (snapshot or hydrated), children validate it directly;
 *  - as a cross-entity child of the Order combine: the validated model is an
 *    order — the combine traverses order.customer_id → CustomerRepository via
 *    the hydration provider and validates children against the hydrated,
 *    EAV-complete customer. Of a guest, only the name, the email address and
 *    the orders with this address are known.
 */
class Combine extends AbstractWorkflowCombine
{
    /** Marks somebody without an account */
    public const KEY_IS_GUEST = '__is_guest';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Attribute $conditionAttribute,
        private readonly RelationPool $relationPool,
        private readonly RecordAccess $recordAccess,
        private readonly AggregateProviderPool $aggregateProviderPool,
        private readonly DataObjectFactory $dataObjectFactory,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getNewChildSelectOptions()
    {
        $attributeOptions = [];
        foreach ($this->conditionAttribute->loadAttributeOptions()->getAttributeOption() as $code => $label) {
            $attributeOptions[] = ['value' => Attribute::class . '|' . $code, 'label' => $label];
        }
        return array_merge_recursive(
            parent::getNewChildSelectOptions(),
            [
                ['value' => self::class, 'label' => __('Group of conditions')],
                ['label' => __('Customer'), 'value' => $attributeOptions],
            ],
            $this->relatedEntityChildOptions($this->relationPool, HydrationProviderInterface::TYPE_CUSTOMER)
        );
    }

    /**
     * @param DataObject $model
     * @throws AuthorizationException when somebody tests an order and may not see its customer
     */
    public function validate(DataObject $model): bool
    {
        return $this->setCheckResult($this->validateModel($this->resolveCustomer($model)));
    }

    private function resolveCustomer(DataObject $model): DataObject
    {
        $contextType = (string)($model->getData(HydrationProviderInterface::KEY_ENTITY_TYPE) ?? '');
        if ($contextType === HydrationProviderInterface::TYPE_CUSTOMER || $contextType === '') {
            // Already a customer model (or an unwired bare snapshot): validate in place
            return $model;
        }
        $this->recordAccess->assertAllowed(HydrationProviderInterface::TYPE_CUSTOMER);
        $customerId = (int)($model->getData('customer_id') ?: 0);
        $customer = $customerId <= 0 ? null : $this->getHydrationProvider($model)?->getEntity(
            HydrationProviderInterface::TYPE_CUSTOMER,
            $customerId,
            (bool)$model->getData(HydrationProviderInterface::KEY_FRESH)
        );
        $customer ??= $this->createGuest($model);
        $this->propagateHydrationKeys(
            $model,
            $customer,
            HydrationProviderInterface::TYPE_CUSTOMER,
            $customer->getData(self::KEY_IS_GUEST) ? 0 : $customerId
        );
        return $customer;
    }

    /**
     * @param DataObject $record an order, a cart ...
     */
    private function createGuest(DataObject $record): DataObject
    {
        $email = trim((string) $record->getData('customer_email'));
        $storeId = (int) $record->getData('store_id');

        return $this->dataObjectFactory->create(['data' => [
            self::KEY_IS_GUEST => true,
            'email' => $email,
            'firstname' => $record->getData('customer_firstname'),
            'lastname' => $record->getData('customer_lastname'),
            'group_id' => GroupInterface::NOT_LOGGED_IN_ID,
        ] + $this->aggregateProviderPool->getGuestAggregates(
            HydrationProviderInterface::TYPE_CUSTOMER,
            $email,
            $storeId
        )]);
    }
}
