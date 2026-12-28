<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as CustomerGroupCollectionFactory;
use Magento\Payment\Model\Config\Source\Allmethods as PaymentMethods;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Shipping\Model\Config\Source\Allmethods as ShippingMethods;
use Magento\Store\Model\System\Store;
use MageOS\Workflows\Model\Option\DirectoryOptions;
use MageOS\WorkflowsSales\Model\Option\CartPriceRuleOptionSource;

/**
 * The choices for conditions on orders, carts, invoices and shipments
 */
class SalesOptions
{
    public function __construct(
        private readonly OrderConfig $orderConfig,
        private readonly CustomerGroupCollectionFactory $customerGroupCollectionFactory,
        private readonly Store $store,
        private readonly PaymentMethods $paymentMethods,
        private readonly ShippingMethods $shippingMethods,
        private readonly DirectoryOptions $directory,
        private readonly CartPriceRuleOptionSource $cartPriceRules
    ) {
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getStatuses(): array
    {
        return $this->orderConfig->getStatuses();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getStates(): array
    {
        return $this->orderConfig->getStates();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getCustomerGroups(): array
    {
        return $this->customerGroupCollectionFactory->create()->toOptionArray();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getStores(): array
    {
        return $this->store->getStoreValuesForForm();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getWebsites(): array
    {
        return $this->store->getWebsiteValuesForForm();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getPaymentMethods(): array
    {
        return $this->paymentMethods->toOptionArray();
    }

    /**
     * "Flat Rate: Fixed" instead of "[flatrate] Fixed"
     *
     * @return array<int|string, mixed>
     */
    public function getShippingMethods(): array
    {
        $options = [];
        foreach ($this->shippingMethods->toOptionArray() as $carrier) {
            foreach (is_array($carrier['value']) ? $carrier['value'] : [] as $method) {
                $title = (string) preg_replace('/^\[[^\]]*\]\s*/', '', (string) $method['label']);
                $options[] = [
                    'value' => $method['value'],
                    'label' => trim(((string) $carrier['label']) . ': ' . $title, ' :'),
                ];
            }
        }
        return $options;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getCurrencies(): array
    {
        return $this->directory->getCurrencies();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getRegions(): array
    {
        return $this->directory->getRegions();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getCountries(): array
    {
        return $this->directory->getCountries();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getCartPriceRules(): array
    {
        return $this->cartPriceRules->all();
    }
}
