<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsSales\Model\InventorySources;
use MageOS\WorkflowsSales\Model\OrderLock;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.create_shipment: ships everything that isn't shipped yet. canShip()
 * makes a second run skip instead of shipping twice.
 */
class CreateShipment extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    SummarizesResultInterface
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param ShipOrderInterface $shipOrder
     * @param InventorySources $sources
     * @param ShipmentCreationArgumentsInterfaceFactory $argumentsFactory
     * @param ShipmentCreationArgumentsExtensionInterfaceFactory $extensionFactory
     * @param ShipmentRepositoryInterface $shipmentRepository
     * @param OrderLock $orderLock
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly ShipOrderInterface $shipOrder,
        private readonly InventorySources $sources,
        private readonly ShipmentCreationArgumentsInterfaceFactory $argumentsFactory,
        private readonly ShipmentCreationArgumentsExtensionInterfaceFactory $extensionFactory,
        private readonly ShipmentRepositoryInterface $shipmentRepository,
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
        return 'order.create_shipment';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Create Shipment');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Creates a shipment with all items that haven\'t been shipped yet.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        $form = [
            [
                'name' => 'notify',
                'label' => (string)__('Send the shipment email to the customer'),
                'type' => 'boolean',
                'required' => false,
                'default' => false,
            ],
        ];
        $sources = $this->sources->getEnabled();
        if (count($sources) > 1) {
            $options = [['value' => '', 'label' => (string)__('Choose automatically')]];
            foreach ($sources as $code => $name) {
                $options[] = ['value' => (string)$code, 'label' => $name];
            }
            $form[] = [
                'name' => 'source_code',
                'label' => (string)__('Ship from'),
                'type' => 'select',
                'required' => false,
                'help' => (string)__(
                    'Automatically means the location the customer picks the order up at, otherwise the source '
                    . 'your shop chooses.'
                ),
                'options' => $options,
            ];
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
            'source_code' => (string)__('Source it ships from'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        return (string)__('Shipment created');
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->orderLock->with($this->loadOrder($ctx), fn () => $this->createShipment($ctx, $config));
    }

    /**
     * Ship what is left of the order
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return ActionResultInterface
     */
    private function createShipment(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $sourceCode = $this->sourceFor($order, $config);
        $stop = $this->check($order, $sourceCode);
        if ($stop !== null) {
            return $stop;
        }
        $notify = $this->boolConfig($config, 'notify');

        try {
            // Empty items = everything that can be shipped
            $shipmentId = $this->shipOrder->execute(
                (int)$order->getEntityId(),
                [],
                $notify,
                false,
                null,
                [],
                [],
                $sourceCode === null ? null : $this->shipFrom($sourceCode)
            );
        } catch (LocalizedException $e) {
            return ActionResult::failure((string)__(
                'Couldn\'t ship order %1: %2 Check that all items are in stock at the source it ships from.',
                $order->getIncrementId(),
                $this->reason($e)
            ));
        } catch (\Exception $e) {
            // A lock or a lost connection may be gone on the next try
            return ActionResult::failure(
                (string)__('Couldn\'t ship order %1: %2', $order->getIncrementId(), $this->reason($e)),
                true
            );
        }

        return ActionResult::success([
            'shipment_id' => (int)$shipmentId,
            'source_code' => $sourceCode ?? $this->chosenSource((int)$shipmentId),
            'notify' => $notify,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $sourceCode = $this->sourceFor($order, $config);
        $stop = $this->check($order, $sourceCode);
        if ($stop !== null) {
            return $stop;
        }
        $would = $sourceCode === null
            ? __('Ship order %1', $order->getIncrementId())
            : __('Ship order %1 from %2', $order->getIncrementId(), $this->sources->getEnabled()[$sourceCode]);
        if ($this->boolConfig($config, 'notify')) {
            $would = __('%1 and email the customer', $would);
        }
        $this->rememberDocument($ctx, $order, 'shipment');

        return $this->simulated((string)$would);
    }

    /**
     * The chosen source. Orders for in-store pickup leave from the location the customer chose.
     *
     * @param Order $order
     * @param array<string, mixed> $config
     * @return string|null null lets the shop choose
     */
    private function sourceFor(Order $order, array $config): ?string
    {
        $extension = $order->getExtensionAttributes();
        $pickup = $extension !== null && method_exists($extension, 'getPickupLocationCode')
            ? (string)$extension->getPickupLocationCode()
            : '';
        return $this->stringConfig($config, 'source_code', $pickup === '' ? null : $pickup);
    }

    /**
     * The source the shop chose; empty without the inventory modules
     *
     * @param int $shipmentId
     * @return string
     */
    private function chosenSource(int $shipmentId): string
    {
        $extension = $this->shipmentRepository->get($shipmentId)->getExtensionAttributes();

        return $extension !== null && method_exists($extension, 'getSourceCode')
            ? (string)$extension->getSourceCode()
            : '';
    }

    /**
     * Why there is nothing to ship, or null
     *
     * @param Order $order
     * @param string|null $sourceCode
     * @return ActionResult|null
     */
    private function check(Order $order, ?string $sourceCode): ?ActionResult
    {
        if (!$order->canShip()) {
            $obstacle = $this->getObstacle($order);

            return $obstacle !== null
                ? ActionResult::failure($obstacle)
                : ActionResult::skipped((string)__('Order %1 has nothing left to ship', $order->getIncrementId()));
        }
        if ($sourceCode !== null && !isset($this->sources->getEnabled()[$sourceCode])) {
            return ActionResult::failure((string)__(
                'The source "%1" doesn\'t exist or is switched off. Choose another one in this step.',
                $sourceCode
            ));
        }
        return null;
    }

    /**
     * Arguments that tell Magento which source to ship from
     *
     * @param string $sourceCode
     * @return ShipmentCreationArgumentsInterface
     */
    private function shipFrom(string $sourceCode): ShipmentCreationArgumentsInterface
    {
        // The setter comes from the inventory modules, which exist when a source does
        $extension = $this->extensionFactory->create();
        if (method_exists($extension, 'setSourceCode')) {
            $extension->setSourceCode($sourceCode);
        }
        $arguments = $this->argumentsFactory->create();
        $arguments->setExtensionAttributes($extension);
        return $arguments;
    }
}
