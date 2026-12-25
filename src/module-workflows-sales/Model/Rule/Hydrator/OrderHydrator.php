<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Hydrator;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Model\Product\Pictures;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\WorkflowsSales\Model\OrderTotals;

/**
 * sales_order hydrator: flat order data enriched with `items`, `payment`,
 * a flat `payment_method` and flat billing_/shipping_ address basics
 * (country, region name, postcode, city) — mirroring the trigger snapshot
 * shape — plus the lifecycle-flag aggregates (can_invoice, can_ship,
 * can_creditmemo, is_virtual, invoice_count, shipment_count) contributed to
 * the order root through AggregateProviderPool. The aggregates
 * exist ONLY on hydrated orders — trigger snapshots never carry them — so
 * conditions on them always classify as needs_hydration and resolve in phase 2.
 */
class OrderHydrator implements EntityHydratorInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EntityDataConverter $dataConverter,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly AggregateProviderPool $aggregateProviderPool,
        private readonly OrderTotals $orderTotals,
        private readonly Pictures $pictures
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        try {
            $order = $this->orderRepository->get($entityId);
        } catch (NoSuchEntityException | LocalizedException) {
            return null;
        }

        $data = $this->dataConverter->toFlatArray($order, OrderInterface::class);
        // Magento 2.4.5 stores no group for guests who order over the API
        $data['customer_group_id'] ??= 0;
        $items = [];
        foreach ($order->getItems() ?: [] as $item) {
            $items[] = $this->dataConverter->toFlatArray($item, OrderItemInterface::class);
        }
        $data['items'] = $this->pictures->addToItems($items, (int) $order->getStoreId());
        $data['totals'] = $this->orderTotals->get($data);
        $payment = $order->getPayment();
        if ($payment !== null) {
            $data['payment'] = $this->dataConverter->toFlatArray($payment, OrderPaymentInterface::class);
            $data['payment_method'] = $payment->getMethod();
        }

        $billing = $order->getBillingAddress();
        if ($billing !== null) {
            $data['billing_country'] = $billing->getCountryId();
            $data['billing_region'] = $billing->getRegion();
            $data['billing_postcode'] = $billing->getPostcode();
            $data['billing_city'] = $billing->getCity();
            $data['billing_address'] = $this->getAddress($billing);
        }
        $shipping = $order instanceof Order ? $order->getShippingAddress() : null;
        if ($shipping !== null) {
            $data['shipping_country'] = $shipping->getCountryId();
            $data['shipping_region'] = $shipping->getRegion();
            $data['shipping_postcode'] = $shipping->getPostcode();
            $data['shipping_city'] = $shipping->getCity();
            $data['shipping_address'] = $this->getAddress($shipping);
        }

        $data = array_merge(
            $data,
            $this->aggregateProviderPool->getAggregates(HydrationProviderInterface::TYPE_ORDER, $entityId)
        );

        return $this->dataObjectFactory->create(['data' => $data]);
    }

    /**
     * What people write on a parcel
     *
     * @return array<string, mixed>
     */
    private function getAddress(OrderAddressInterface $address): array
    {
        return [
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'company' => $address->getCompany(),
            'street' => implode(', ', array_filter((array) $address->getStreet())),
            'postcode' => $address->getPostcode(),
            'city' => $address->getCity(),
            'region' => $address->getRegion(),
            'country_id' => $address->getCountryId(),
            'telephone' => $address->getTelephone(),
            'email' => $address->getEmail(),
            'vat_id' => $address->getVatId(),
        ];
    }
}
