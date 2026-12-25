<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order\Shipment\Track;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;

/**
 * Publishes sales.shipment.tracking_added when a shipment gets a tracking number. The record of
 * the event is the order.
 */
class ShipmentTrackingAddedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.shipment.tracking_added';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly FirstSave $firstSave
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $track = $observer->getEvent()->getData('data_object');
        if (!$track instanceof Track) {
            return;
        }

        $orderId = (int)$track->getOrderId();
        if ($orderId <= 0 || !$this->firstSave->isFirst($track)) {
            return;
        }

        $this->eventPublisher->publishSafely(self::EVENT_NAME, fn (): array => [
            // 'id' hydrates the parent order via OrderRepositoryInterface::get($id)
            'id' => $orderId,
            'entity_id' => $orderId,
            'order_id' => $orderId,
            'carrier_code' => (string)$track->getCarrierCode(),
            'title' => (string)$track->getTitle(),
            'track_number' => (string)$track->getTrackNumber(),
            'shipment_increment_id' => $this->shipmentIncrementId($track),
            'store_id' => (int)$track->getStoreId(),
        ]);
    }

    /**
     * Null when the shipment isn't loaded with the number
     */
    private function shipmentIncrementId(Track $track): ?string
    {
        $shipment = $track->getShipment();
        if ($shipment === null || !method_exists($shipment, 'getIncrementId')) {
            return null;
        }
        $increment = $shipment->getIncrementId();
        return $increment !== null ? (string)$increment : null;
    }
}
