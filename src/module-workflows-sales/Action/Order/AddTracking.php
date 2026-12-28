<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\TrackFactory;
use Magento\Shipping\Model\Config as ShippingConfig;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.add_tracking: adds a tracking number to the shipment that started the
 * workflow, otherwise to the order's latest one.
 *
 * An order without a shipment is a final failure: a retry can't change that.
 */
class AddTracking extends AbstractOrderAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const OTHER_CARRIER = 'custom';

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param TrackFactory $trackFactory
     * @param ShipmentRepositoryInterface $shipmentRepository
     * @param ShippingConfig $shippingConfig
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly TrackFactory $trackFactory,
        private readonly ShipmentRepositoryInterface $shipmentRepository,
        private readonly ShippingConfig $shippingConfig,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.add_tracking';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Add Tracking Number');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Adds a tracking number to the order\'s shipment, so the customer can follow '
            . 'the parcel.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        $options = [];
        foreach ($this->carrierNames() as $code => $name) {
            $options[] = ['value' => $code, 'label' => $name];
        }
        return [
            [
                'name' => 'carrier_code',
                'label' => (string)__('Carrier'),
                'type' => 'select',
                'required' => true,
                'options' => $options,
            ],
            [
                'name' => 'track_number',
                'label' => (string)__('Tracking number'),
                'type' => 'text',
                'required' => true,
            ],
            [
                'name' => 'title',
                'label' => (string)__('Carrier name for the customer'),
                'type' => 'text',
                'required' => false,
                'help' => (string)__('Leave empty to use the name of the carrier.'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'track_number' => (string)__('Tracking number'),
            'title' => (string)__('Carrier name'),
            'shipment_id' => (string)__('Shipment ID'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$order, $shipment, $carrierCode, $trackNumber] = $prepared;
        $names = $this->carrierNames();
        $title = $this->stringConfig($config, 'title', $names[$carrierCode] ?? $carrierCode);

        try {
            $track = $this->trackFactory->create();
            $track->setCarrierCode($carrierCode);
            $track->setTitle($title);
            $track->setTrackNumber($trackNumber);
            $shipment->addTrack($track);
            $this->shipmentRepository->save($shipment);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__(
                    'Couldn\'t add the tracking number to order %1: %2',
                    $order->getIncrementId(),
                    $this->reason($e)
                ),
                !$e instanceof LocalizedException
            );
        }

        return ActionResult::success([
            'shipment_id' => (int)$shipment->getEntityId(),
            'carrier_code' => $carrierCode,
            'track_number' => $trackNumber,
            'title' => $title,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$order, , , $trackNumber] = $prepared;
        $this->rememberNoChange($ctx);
        return $this->simulated((string)__(
            'Add the tracking number "%1" to the shipment of order %2',
            $trackNumber,
            $order->getIncrementId()
        ));
    }

    /**
     * What to add to which shipment, or why there is nothing to do
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, Shipment|null, string, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $carrierCode = $this->stringConfig($config, 'carrier_code');
        if ($carrierCode === null) {
            return $this->missingConfig('carrier_code');
        }
        $trackNumber = $this->stringConfig($config, 'track_number');
        if ($trackNumber === null) {
            return $this->missingConfig('track_number');
        }
        $order = $this->loadOrder($ctx);
        /** @var Shipment[] $shipments */
        $shipments = $order->getShipmentsCollection()->getItems();
        $shipment = $this->currentDocument($ctx, 'shipment', $shipments);
        if ($shipment === null && $this->wouldHaveDocument($ctx, $order, 'shipment')) {
            return [$order, null, $carrierCode, $trackNumber];
        }
        if ($shipment === null) {
            return ActionResult::failure((string)__(
                'Order %1 has no shipment yet. Add the step "Create Shipment" before this one.',
                $order->getIncrementId()
            ));
        }
        foreach ($shipments as $existing) {
            foreach ($existing->getAllTracks() as $track) {
                if ((string)$track->getTrackNumber() === $trackNumber) {
                    return ActionResult::skipped((string)__(
                        'Order %1 already has the tracking number "%2"',
                        $order->getIncrementId(),
                        $trackNumber
                    ));
                }
            }
        }
        return [$order, $shipment, $carrierCode, $trackNumber];
    }

    /**
     * Carriers with tracking, as on the shipment page in the admin
     *
     * @return array<string, string>
     */
    private function carrierNames(): array
    {
        $names = [self::OTHER_CARRIER => (string)__('Other carrier')];
        try {
            foreach ($this->shippingConfig->getAllCarriers() as $code => $carrier) {
                if ($carrier->isTrackingAvailable()) {
                    $names[(string)$code] = trim((string)$carrier->getConfigData('title')) ?: (string)$code;
                }
            }
        } catch (\Throwable $e) {
            // A broken carrier module must not take down the workflow editor
            return $names;
        }
        return $names;
    }
}
