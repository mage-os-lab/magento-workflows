<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Option;

use Magento\Directory\Model\Config\Source\Country;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Directory\Model\ResourceModel\Region\CollectionFactory;
use Magento\Framework\Locale\ListsInterface;

/**
 * Countries, regions and currencies as choices for conditions
 */
class DirectoryOptions
{
    /** @var array<int, array{value: string, label: string}>|null */
    private ?array $regions = null;

    public function __construct(
        private readonly Country $country,
        private readonly CollectionFactory $regionCollectionFactory,
        private readonly CurrencyFactory $currencyFactory,
        private readonly ListsInterface $localeLists
    ) {
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getCountries(): array
    {
        return $this->country->toOptionArray(true);
    }

    /**
     * The names that Magento stores with an address. Only suggestions: where it knows no regions, people type them.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getRegions(): array
    {
        if ($this->regions === null) {
            $countries = array_column($this->getCountries(), 'label', 'value');
            $this->regions = [];
            foreach ($this->regionCollectionFactory->create() as $region) {
                $name = (string) $region->getName();
                $country = (string) $region->getData('country_id');
                $this->regions[] = ['value' => $name, 'label' => $name . ' (' . ($countries[$country] ?? $country) . ')'];
            }
        }
        return $this->regions;
    }

    /**
     * The currencies that customers of any store can pay in
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getCurrencies(): array
    {
        $allowed = $this->currencyFactory->create()->getConfigAllowCurrencies();

        return array_values(array_filter(
            $this->localeLists->getOptionAllCurrencies(),
            static fn (array $option): bool => in_array($option['value'], $allowed, true)
        ));
    }
}
