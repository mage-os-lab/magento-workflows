<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Rule\Hydrator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use MageOS\Workflows\Model\Option\DirectoryOptions;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * Conditions on the default billing and shipping address of a customer: country,
 * region, postcode and city. Without an address, or with an empty field, only
 * "is not" matches.
 *
 * Countries are chosen from a list and compared by their code. Regions are a
 * text with suggestions, compared by the name in the address.
 */
class CustomerDefaultAddressAggregateProvider implements AggregateProviderInterface
{
    /**
     * Attribute code => [label, workflow input type]. Labels are raw strings
     * (__()-wrapped by the consuming condition root).
     */
    private const ATTRIBUTE_METADATA = [
        'default_billing_country' => ['label' => 'Default Billing Country', 'input_type' => 'select'],
        'default_billing_region' => ['label' => 'Default Billing State or Province', 'input_type' => 'string'],
        'default_billing_postcode' => ['label' => 'Default Billing Postcode', 'input_type' => 'string'],
        'default_billing_city' => ['label' => 'Default Billing City', 'input_type' => 'string'],
        'default_shipping_country' => ['label' => 'Default Shipping Country', 'input_type' => 'select'],
        'default_shipping_region' => ['label' => 'Default Shipping State or Province', 'input_type' => 'string'],
        'default_shipping_postcode' => ['label' => 'Default Shipping Postcode', 'input_type' => 'string'],
        'default_shipping_city' => ['label' => 'Default Shipping City', 'input_type' => 'string'],
    ];

    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly DirectoryOptions $directory
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        $metadata = self::ATTRIBUTE_METADATA;
        foreach (['default_billing_', 'default_shipping_'] as $prefix) {
            $metadata[$prefix . 'country']['options'] = $this->directory->getCountries(...);
            $metadata[$prefix . 'region']['options'] = $this->directory->getRegions(...);
        }
        return $metadata;
    }

    /**
     * @return array<string, string> present default-address fields only
     */
    public function getAggregates(int $entityId): array
    {
        try {
            $customer = $this->customerRepository->getById($entityId);
        } catch (\Throwable $e) {
            // Absent/unloadable customer: no default-address leaves (fail-toward-false).
            unset($e);
            return [];
        }

        $addresses = $customer->getAddresses() ?? [];
        $billing = null;
        $shipping = null;
        foreach ($addresses as $address) {
            if ($billing === null && $address->isDefaultBilling()) {
                $billing = $address;
            }
            if ($shipping === null && $address->isDefaultShipping()) {
                $shipping = $address;
            }
        }

        return array_merge(
            $this->addressFields('default_billing_', $billing),
            $this->addressFields('default_shipping_', $shipping)
        );
    }

    /**
     * Flatten one default address into prefixed string leaves, omitting empty
     * fields (and everything when the address itself is absent).
     *
     * @param object|null $address customer address DTO (AddressInterface)
     * @return array<string, string>
     */
    private function addressFields(string $prefix, ?object $address): array
    {
        if ($address === null) {
            return [];
        }

        $region = $address->getRegion();
        // AddressInterface::getRegion() returns a RegionInterface (or null); the
        // condition value is the human region NAME, mirroring what OrderHydrator
        // emits for billing_region/shipping_region.
        $regionName = ($region !== null && method_exists($region, 'getRegion'))
            ? $region->getRegion()
            : null;

        $fields = [
            $prefix . 'country' => $address->getCountryId(),
            $prefix . 'region' => $regionName,
            $prefix . 'postcode' => $address->getPostcode(),
            $prefix . 'city' => $address->getCity(),
        ];

        $result = [];
        foreach ($fields as $code => $value) {
            if ($value !== null && $value !== '') {
                $result[$code] = (string) $value;
            }
        }
        return $result;
    }
}
