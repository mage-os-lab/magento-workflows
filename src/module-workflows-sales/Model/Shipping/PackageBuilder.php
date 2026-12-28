<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Shipping;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order\Shipment;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Store\Model\ScopeInterface;

/**
 * Describes a shipment as one package, with the values the "Create Shipping
 * Label" window in the admin preselects.
 */
class PackageBuilder
{
    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Weight of all products in the shipment, in the store's unit
     *
     * @param Shipment $shipment
     * @return float
     */
    public function getProductWeight(Shipment $shipment): float
    {
        $weight = 0.0;
        foreach ($shipment->getAllItems() as $item) {
            $weight += (float)$item->getWeight() * (float)$item->getQty();
        }
        return round($weight, 4);
    }

    /**
     * Packages in the format Magento's label generator expects
     *
     * @param Shipment $shipment
     * @param AbstractCarrier $carrier
     * @param float $weight
     * @param array<string, float|null> $size length, width and height; null or missing = unknown
     * @return array<int, array<string, array<int|string, mixed>>>
     */
    public function build(Shipment $shipment, AbstractCarrier $carrier, float $weight, array $size): array
    {
        $items = [];
        $value = 0.0;
        foreach ($shipment->getAllItems() as $item) {
            $value += (float)$item->getPrice() * (float)$item->getQty();
            $items[(int)$item->getOrderItemId()] = [
                'qty' => (float)$item->getQty(),
                'customs_value' => (float)$item->getPrice(),
                'price' => (float)$item->getPrice(),
                'name' => (string)$item->getName(),
                'weight' => (float)$item->getWeight(),
                'product_id' => (int)$item->getProductId(),
                'order_item_id' => (int)$item->getOrderItemId(),
            ];
        }

        // The names of the units. The classes with constants for them differ between Magento versions, the values don't.
        $metric = $this->config('general/locale/weight_unit', $shipment) === 'kgs';
        /** @var DataObject $method */
        $method = $shipment->getOrder()->getShippingMethod(true);
        $route = new DataObject([
            'method' => $method->getData('method'),
            'country_shipper' => $this->config(Shipment::XML_PATH_STORE_COUNTRY_ID, $shipment),
            'country_recipient' => $shipment->getOrder()->getShippingAddress()->getCountryId(),
        ]);

        return [1 => [
            'params' => [
                'container' => $this->first($carrier->getContainerTypes($route)),
                'weight' => $weight,
                'weight_units' => $metric ? 'KILOGRAM' : 'POUND',
                'length' => $size['length'] ?? '',
                'width' => $size['width'] ?? '',
                'height' => $size['height'] ?? '',
                'dimension_units' => $metric ? 'CENTIMETER' : 'INCH',
                'customs_value' => round($value, 2),
                'content_type' => $this->first($carrier->getContentTypes($route)),
                'content_type_other' => '',
                'delivery_confirmation' => $this->first($carrier->getDeliveryConfirmationTypes($route)),
            ],
            'items' => $items,
        ]];
    }

    /**
     * Code of the first choice, '' when there is none
     *
     * @param array<int|string, mixed>|bool|null $choices
     * @return string
     */
    private function first(array|bool|null $choices): string
    {
        return is_array($choices) ? (string)array_key_first($choices) : '';
    }

    /**
     * Read a setting of the shipment's store
     *
     * @param string $path
     * @param Shipment $shipment
     * @return string
     */
    private function config(string $path, Shipment $shipment): string
    {
        return (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $shipment->getStoreId());
    }
}
