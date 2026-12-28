<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\App\Request\HttpFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\CarrierFactory;
use Magento\Shipping\Model\Shipping\LabelGenerator;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\WorkflowsSales\Model\OrderLock;
use MageOS\WorkflowsSales\Model\Shipping\PackageBuilder;
use MageOS\WorkflowsSales\Model\Shipping\StoreContact;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.create_label: orders a shipping label from the carrier.
 *
 * A label costs money, so nothing here is retried: a lost answer can still
 * mean a label was bought.
 */
class CreateLabel extends AbstractOrderAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /** "length" alone would clash with the length of an empty list in the editor */
    private const FIELD_PREFIX = 'package_';

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param ShipmentRepositoryInterface $shipmentRepository
     * @param CarrierFactory $carrierFactory
     * @param PackageBuilder $packageBuilder
     * @param LabelGenerator $labelGenerator
     * @param StoreContact $storeContact
     * @param HttpFactory $requestFactory
     * @param OnceGuard $onceGuard
     * @param OrderLock $orderLock
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly ShipmentRepositoryInterface $shipmentRepository,
        private readonly CarrierFactory $carrierFactory,
        private readonly PackageBuilder $packageBuilder,
        private readonly LabelGenerator $labelGenerator,
        private readonly StoreContact $storeContact,
        private readonly HttpFactory $requestFactory,
        private readonly OnceGuard $onceGuard,
        private readonly OrderLock $orderLock,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.create_label';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Create Shipping Label');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Orders a shipping label from the carrier for the latest shipment and adds the tracking number.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        $extras = [
            'weight' => [
                'placeholder' => (string)__('Weight of the products'),
                'help' => (string)__('Leave this empty to add up the weight of all products in the shipment.'),
            ],
            'length' => ['help' => (string)__('Most carriers need the size. Uses the units of your store.')],
        ];
        $form = [];
        foreach ($this->measureNames() as $measure => $name) {
            $form[] = [
                'name' => self::FIELD_PREFIX . $measure,
                'label' => $name,
                'type' => 'text',
                'required' => false,
            ] + ($extras[$measure] ?? []);
        }
        return $form;
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'shipment_id' => (string)__('Shipment ID'),
            'tracking_number' => (string)__('Tracking number'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        return $this->orderLock->with($order, fn () => $this->createLabel($ctx, $order, $config));
    }

    /**
     * Order the label from the carrier
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param array<string, mixed> $config
     * @return ActionResultInterface
     */
    private function createLabel(ExecutionContextInterface $ctx, Order $order, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $order, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$shipment, $packages] = $prepared;

        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return $this->unclear($order);
        }

        $before = count($shipment->getAllTracks());
        try {
            $this->storeContact->setStoreId((int)$shipment->getStoreId());
            $this->labelGenerator->create(
                $shipment,
                $this->requestFactory->create()->setParam('packages', $packages)
            );
            $this->shipmentRepository->save($shipment);
        } catch (CouldNotSaveException $e) {
            return $this->unclear($order);
        } catch (LocalizedException $e) {
            // A clear no, so people may try the step again
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            return ActionResult::failure((string)__(
                'No label for order %1: %2',
                $order->getIncrementId(),
                $this->reason($e)
            ));
        } catch (\Exception $e) {
            return $this->unclear($order);
        }

        $numbers = [];
        foreach (array_slice(array_values($shipment->getAllTracks()), $before) as $track) {
            $numbers[] = (string)$track->getTrackNumber();
        }
        return ActionResult::success([
            'shipment_id' => (int)$shipment->getEntityId(),
            'tracking_number' => implode(', ', $numbers),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $prepared = $this->prepare($ctx, $order, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        $this->rememberNoChange($ctx);
        if ($prepared[0] === null) {
            return $this->simulated(
                (string)__('Order a label for the new shipment of order %1', $order->getIncrementId())
            );
        }
        return $this->simulated((string)__(
            'Order a label for shipment %1 of order %2, package weight %3',
            $prepared[0]->getIncrementId(),
            $order->getIncrementId(),
            $prepared[1][1]['params']['weight']
        ));
    }

    /**
     * What describes the package => name of the field
     *
     * @return array<string, string>
     */
    private function measureNames(): array
    {
        return [
            'weight' => (string)__('Package weight'),
            'length' => (string)__('Length'),
            'width' => (string)__('Width'),
            'height' => (string)__('Height'),
        ];
    }

    /**
     * Everything the carrier needs, or why there is no label to order
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param array<string, mixed> $config
     * @return array{Shipment|null, array<int|string, mixed>}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, Order $order, array $config): array|ActionResult
    {
        /** @var Shipment|null $shipment */
        $shipment = $this->currentDocument($ctx, 'shipment', $order->getShipmentsCollection()->getItems());
        if ($shipment === null && $this->wouldHaveDocument($ctx, $order, 'shipment')) {
            return [null, []];
        }
        if ($shipment === null) {
            return ActionResult::failure((string)__(
                'Order %1 has no shipment yet. Add a "Create Shipment" step before this one.',
                $order->getIncrementId()
            ));
        }
        if ($shipment->getShippingLabel()) {
            return ActionResult::skipped((string)__(
                'Shipment %1 already has a label',
                $shipment->getIncrementId()
            ));
        }
        /** @var DataObject $method */
        $method = $order->getShippingMethod(true);
        $carrier = $this->carrierFactory->create((string)$method->getData('carrier_code'), $shipment->getStoreId());
        if (!$carrier instanceof AbstractCarrier || !$carrier->isShippingLabelsAvailable()) {
            return ActionResult::failure((string)__(
                'The delivery method "%1" doesn\'t offer shipping labels.',
                $order->getShippingDescription()
            ));
        }

        $size = [];
        foreach ($this->measureNames() as $measure => $name) {
            $value = str_replace(',', '.', (string)$this->stringConfig($config, self::FIELD_PREFIX . $measure));
            if ($value !== '' && (!is_numeric($value) || (float)$value <= 0)) {
                return ActionResult::failure((string)__(
                    '"%1" must be a number above zero, such as 12.5, in this step',
                    $name
                ));
            }
            $size[$measure] = $value === '' ? null : (float)$value;
        }
        $weight = $size['weight'] ?? $this->packageBuilder->getProductWeight($shipment);
        if ($weight <= 0) {
            return ActionResult::failure((string)__(
                'The products in order %1 have no weight. Enter a package weight in this step.',
                $order->getIncrementId()
            ));
        }
        return [$shipment, $this->packageBuilder->build($shipment, $carrier, $weight, $size)];
    }

    /**
     * The carrier was asked, but we don't know how it ended
     *
     * @param Order $order
     * @return ActionResult
     */
    private function unclear(Order $order): ActionResult
    {
        return ActionResult::failure((string)__(
            'The carrier didn\'t give a clear answer, so there may already be a label for order %1. '
            . 'Check your carrier account before you order another one.',
            $order->getIncrementId()
        ));
    }
}
