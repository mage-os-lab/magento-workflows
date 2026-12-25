<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\CreateShipment;
use MageOS\WorkflowsSales\Model\InventorySources;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderLock;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeShipmentRepository;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour coverage for order.create_shipment: a regression here ships
 * goods twice under queue redelivery. Pins the promises in docs/07-actions.md
 * (canShip() guard, ShipOrderInterface) and docs/08-execution-model.md
 * (at-least-once delivery, retryable flag).
 */
class CreateShipmentBehaviorTest extends TestCase
{
    private FakeOrderLock $orderLock;

    public function testExecuteSkipsWhenOrderCannotBeShippedAndNeverCallsShipService(): void
    {
        $order = $this->createFakeOrder(canShip: false);
        $shipOrder = $this->createRecordingShipOrder();
        $action = $this->createAction($order, $shipOrder);

        $result = $action->execute($this->createContext(), []);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertFalse($result->isFailure());
        $this->assertSame(0, $shipOrder->calls, 'An unshippable order must never reach ShipOrderInterface');
        $this->assertStringContainsString('has nothing left to ship', (string)($result->getOutput()['reason'] ?? ''));
    }

    public function testExecuteShipsExactlyOnceOnHappyPath(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder(shipmentId: 701);
        $action = $this->createAction($order, $shipOrder);

        $result = $action->execute($this->createContext(), []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(1, $shipOrder->calls, 'Happy path must call ShipOrderInterface exactly once');
        $this->assertSame(1, $this->orderLock->uses);
        $this->assertSame(42, $shipOrder->lastOrderId);
        $this->assertSame([], $shipOrder->lastItems, 'Empty items = ship everything shippable');
        $this->assertFalse($shipOrder->lastNotify, 'notify must default to false');
        $this->assertSame(701, $result->getOutput()['shipment_id']);
    }

    public function testExecutePassesNotifyConfigThroughToShipService(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder(shipmentId: 702);
        $action = $this->createAction($order, $shipOrder);

        $result = $action->execute($this->createContext(), ['notify' => true]);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($shipOrder->lastNotify);
        $this->assertTrue($result->getOutput()['notify']);
    }

    public function testExecuteLocalizedExceptionIsTerminalFailure(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder();
        $shipOrder->throwOnExecute = new LocalizedException(new Phrase('Shipment Document Validation Error'));
        $action = $this->createAction($order, $shipOrder);

        $result = $action->execute($this->createContext(), []);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable(), 'A state/config problem must not burn the retry queue');
        $this->assertStringContainsString('Shipment Document Validation Error', (string)$result->getError());
    }

    public function testExecuteGenericExceptionIsRetryableFailure(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder();
        $shipOrder->throwOnExecute = new \RuntimeException('MySQL server has gone away');
        $action = $this->createAction($order, $shipOrder);

        $result = $action->execute($this->createContext(), []);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isRetryable(), 'Infrastructure flakiness must be redelivered via the queue');
        $this->assertStringContainsString('gone away', (string)$result->getError());
    }

    public function testSimulateNeverCallsShipService(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder();
        $action = $this->createAction($order, $shipOrder);

        $result = $action->simulate($this->createContext(), []);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getOutput()['simulated']);
        $this->assertSame(0, $shipOrder->calls, 'simulate() must not ship goods');
    }

    public function testShipsFromTheChosenSource(): void
    {
        $order = $this->createFakeOrder(canShip: true);
        $shipOrder = $this->createRecordingShipOrder();
        $action = $this->createAction($order, $shipOrder, ['berlin' => 'Berlin', 'munich' => 'Munich']);

        $result = $action->execute($this->createContext(), ['source_code' => 'munich']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('munich', $shipOrder->lastArguments->getExtensionAttributes()->sourceCode);
        $this->assertSame('munich', $result->getOutput()['source_code']);

        $result = $action->execute($this->createContext(), []);
        $this->assertNull($shipOrder->lastArguments, 'without a choice the shop decides');
        $this->assertSame('berlin', $result->getOutput()['source_code'], 'and later steps still know which');
    }

    public function testAPickupOrderLeavesFromItsPickupLocation(): void
    {
        $order = $this->createFakeOrder(canShip: true, pickupLocation: 'munich');
        $shipOrder = $this->createRecordingShipOrder();
        $action = $this->createAction($order, $shipOrder, ['berlin' => 'Berlin', 'munich' => 'Munich']);

        $action->execute($this->createContext(), []);

        $this->assertSame('munich', $shipOrder->lastArguments->getExtensionAttributes()->sourceCode);
    }

    public function testAnUnknownSourceFailsBeforeShipping(): void
    {
        $shipOrder = $this->createRecordingShipOrder();
        $action = $this->createAction($this->createFakeOrder(canShip: true), $shipOrder, ['berlin' => 'Berlin']);

        foreach (['execute', 'simulate'] as $method) {
            $result = $action->$method($this->createContext(), ['source_code' => 'gone']);

            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString('"gone"', (string)$result->getError());
        }
        $this->assertSame(0, $shipOrder->calls);
    }

    public function testSourceIsOnlyOfferedWhenThereIsAChoice(): void
    {
        $names = fn (array $sources): array => array_column(
            $this->createAction($this->createFakeOrder(true), $this->createRecordingShipOrder(), $sources)
                ->getConfigForm(),
            'name'
        );

        $this->assertSame(['notify'], $names([]));
        $this->assertSame(['notify'], $names(['default' => 'Default']));
        $this->assertSame(['notify', 'source_code'], $names(['berlin' => 'Berlin', 'munich' => 'Munich']));
    }

    private function createAction(Order $order, ShipOrderInterface $shipOrder, array $sources = []): CreateShipment
    {
        $arguments = new class extends ShipmentCreationArgumentsInterfaceFactory {
            public function __construct()
            {
            }
            public function create(array $data = [])
            {
                return new class implements ShipmentCreationArgumentsInterface {
                    private ?object $extension = null;
                    public function getExtensionAttributes()
                    {
                        return $this->extension;
                    }
                    public function setExtensionAttributes(
                        ShipmentCreationArgumentsExtensionInterface $extensionAttributes
                    ) {
                        $this->extension = $extensionAttributes;
                        return $this;
                    }
                };
            }
        };
        $extension = new class extends ShipmentCreationArgumentsExtensionInterfaceFactory {
            public function __construct()
            {
            }
            public function create(array $data = [])
            {
                return new class implements ShipmentCreationArgumentsExtensionInterface {
                    public ?string $sourceCode = null;
                    public function setSourceCode($sourceCode)
                    {
                        $this->sourceCode = $sourceCode;
                        return $this;
                    }
                    public function getSourceCode()
                    {
                        return $this->sourceCode;
                    }
                };
            }
        };
        $inventorySources = new class($sources) extends InventorySources {
            public function __construct(private readonly array $sources)
            {
            }
            public function getEnabled(): array
            {
                return $this->sources;
            }
        };

        return new CreateShipment(
            $this->createRepositoryReturning($order),
            $shipOrder,
            $inventorySources,
            $arguments,
            $extension,
            new FakeShipmentRepository('berlin'),
            $this->orderLock = new FakeOrderLock()
        );
    }

    private function createContext(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42));
    }

    private function createFakeOrder(bool $canShip, string $pickupLocation = ''): Order
    {
        $order = new class extends Order {
            public bool $canShipFlag = false;
            public string $pickupLocation = '';
            public function __construct()
            {
            }
            public function getEntityId(): int
            {
                return 42;
            }
            public function getIncrementId(): string
            {
                return '100000042';
            }
            public function getState(): string
            {
                return Order::STATE_COMPLETE;
            }
            public function getStatusLabel()
            {
                return 'Complete';
            }
            public function getExtensionAttributes()
            {
                return new class($this->pickupLocation) {
                    public function __construct(private readonly string $pickupLocation)
                    {
                    }
                    public function getPickupLocationCode()
                    {
                        return $this->pickupLocation ?: null;
                    }
                };
            }
            public function canShip(): bool
            {
                return $this->canShipFlag;
            }
        };
        $order->canShipFlag = $canShip;
        $order->pickupLocation = $pickupLocation;
        return $order;
    }

    private function createRepositoryReturning(Order $order): OrderRepositoryInterface
    {
        return new class($order) implements OrderRepositoryInterface {
            public function __construct(private readonly Order $order)
            {
            }
            public function get($id)
            {
                return $this->order;
            }
            public function getList($searchCriteria) { throw new \BadMethodCallException(__METHOD__); }
            public function delete($entity) { throw new \BadMethodCallException(__METHOD__); }
            public function save($entity) { throw new \BadMethodCallException(__METHOD__); }
            public function deleteById($id) { throw new \BadMethodCallException(__METHOD__); }
        };
    }

    private function createRecordingShipOrder(int $shipmentId = 700)
    {
        return new class($shipmentId) implements ShipOrderInterface {
            public int $calls = 0;
            public ?int $lastOrderId = null;
            public ?array $lastItems = null;
            public ?bool $lastNotify = null;
            public ?object $lastArguments = null;
            public ?\Throwable $throwOnExecute = null;
            public function __construct(private readonly int $shipmentId)
            {
            }
            public function execute(
                $orderId,
                array $items = [],
                $notify = false,
                $appendComment = false,
                $comment = null,
                array $tracks = [],
                array $packages = [],
                $arguments = null
            ): int {
                $this->calls++;
                $this->lastOrderId = (int)$orderId;
                $this->lastItems = $items;
                $this->lastNotify = (bool)$notify;
                $this->lastArguments = $arguments;
                if ($this->throwOnExecute !== null) {
                    throw $this->throwOnExecute;
                }
                return $this->shipmentId;
            }
        };
    }
}
