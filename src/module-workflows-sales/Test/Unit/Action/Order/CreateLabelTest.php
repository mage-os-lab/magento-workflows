<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\HttpFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order\Shipment;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\CarrierFactory;
use Magento\Shipping\Model\Shipping\LabelGenerator;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\CreateLabel;
use MageOS\WorkflowsSales\Model\Shipping\PackageBuilder;
use MageOS\WorkflowsSales\Model\Shipping\StoreContact;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderLock;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeShipmentRepository;
use PHPUnit\Framework\TestCase;

class CreateLabelTest extends TestCase
{
    private FakeOrder $order;
    private bool $offersLabels = true;
    private object $generator;
    private FakeShipmentRepository $shipments;
    private CreateLabel $action;
    private FakeOrderLock $orderLock;

    public function setUp(): void
    {
        $this->order = new FakeOrder();
        $this->generator = new class extends LabelGenerator {
            public int $calls = 0;
            public array $packages = [];
            public ?\Throwable $throw = null;

            public function __construct()
            {
            }

            public function create(Shipment $shipment, RequestInterface $request)
            {
                $this->calls++;
                $this->packages = $request->getParam('packages');
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                $shipment->label = 'PDF';
                $shipment->tracks[] = 'TRACK-1';
            }
        };
        $this->shipments = new FakeShipmentRepository();
        $this->action = $this->action();
    }

    public function testAnOrderWithoutShipmentFails(): void
    {
        $result = $this->action->execute($this->ctx(), []);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertSame(0, $this->generator->calls);
    }

    public function testOrdersALabelForTheLatestShipment(): void
    {
        $this->order->shipments = [3 => $this->shipment(3), 4 => $this->shipment(4)];

        $result = $this->action->execute($this->ctx(), ['package_length' => '30,5']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['shipment_id' => 4, 'tracking_number' => 'TRACK-1'], $result->getOutput());
        $this->assertSame([4], $this->shipments->saved);
        $this->assertSame(1, $this->orderLock->uses);

        $params = $this->generator->packages[1]['params'];
        $this->assertSame(3.0, $params['weight'], 'two products of 1.5');
        $this->assertSame('KILOGRAM', $params['weight_units']);
        $this->assertSame(30.5, $params['length']);
        $this->assertSame('BOX', $params['container']);
        $this->assertSame(20.0, $params['customs_value']);
        $this->assertSame(2.0, $this->generator->packages[1]['items'][7]['qty']);
    }

    public function testUsesTheShipmentThatStartedTheWorkflow(): void
    {
        $this->order->shipments = [3 => $this->shipment(3), 4 => $this->shipment(4)];

        $result = $this->action->execute($this->ctx(['shipment' => ['entity_id' => '3']]), []);

        $this->assertSame(3, $result->getOutput()['shipment_id']);
    }

    public function testStopsWithoutAskingTheCarrier(): void
    {
        $labelled = $this->shipment(3);
        $labelled->label = 'PDF';
        $this->order->shipments = [3 => $labelled];
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->action->execute($this->ctx(), [])->getStatus());

        $this->order->shipments = [4 => $this->shipment(4)];
        $this->offersLabels = false;
        $this->assertStringContainsString(
            'doesn\'t offer shipping labels',
            (string)$this->action()->execute($this->ctx(), [])->getError()
        );
        $this->assertSame(0, $this->generator->calls);
    }

    public function testRejectsBadSizes(): void
    {
        $this->order->shipments = [3 => $this->shipment(3)];

        foreach ([['package_weight' => 'heavy'], ['package_weight' => '0'], ['package_height' => '-1']] as $config) {
            $result = $this->action->execute($this->ctx(), $config);
            $this->assertTrue($result->isFailure());
            $this->assertStringContainsString('above zero', (string)$result->getError());
        }
        $this->assertSame(0, $this->generator->calls);
    }

    public function testCarrierRefusalIsFinalButPeopleCanTryAgain(): void
    {
        $this->order->shipments = [3 => $this->shipment(3)];
        $this->generator->throw = new LocalizedException(new Phrase('Unknown address'));

        $result = $this->action->execute($this->ctx(), []);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('Unknown address', (string)$result->getError());
        $this->assertSame([], $this->shipments->saved);

        $this->generator->throw = null;
        $this->assertTrue($this->action->execute($this->ctx(), [])->isSuccess());
    }

    public function testNeverOrdersASecondLabelAfterAnUnclearAnswer(): void
    {
        $this->order->shipments = [3 => $this->shipment(3)];
        $this->generator->throw = new \RuntimeException('Timeout');

        $first = $this->action->execute($this->ctx(), []);
        $second = $this->action->execute($this->ctx(), []);

        foreach ([$first, $second] as $result) {
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString('may already be a label', (string)$result->getError());
        }
        $this->assertSame(1, $this->generator->calls);
    }

    public function testSimulateOrdersNothing(): void
    {
        $this->order->shipments = [3 => $this->shipment(3)];

        $this->assertTrue($this->action->simulate($this->ctx(), [])->isSuccess());
        $this->assertSame(0, $this->generator->calls);
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }

    private function shipment(int $id): Shipment
    {
        return new class ($id, $this->order) extends Shipment {
            public string $label = '';
            public array $tracks = [];

            public function __construct(private readonly int $number, private readonly FakeOrder $fakeOrder)
            {
            }

            public function getEntityId()
            {
                return $this->number;
            }

            public function getIncrementId()
            {
                return '20000000' . $this->number;
            }

            public function getStoreId()
            {
                return 1;
            }

            public function getOrder()
            {
                return $this->fakeOrder;
            }

            public function getShippingLabel()
            {
                return $this->label;
            }

            public function getAllTracks()
            {
                return array_map(static fn (string $number) => new class ($number) {
                    public function __construct(private readonly string $number)
                    {
                    }

                    public function getTrackNumber(): string
                    {
                        return $this->number;
                    }
                }, $this->tracks);
            }

            public function getAllItems()
            {
                return [new DataObject([
                    'order_item_id' => 7, 'qty' => 2, 'price' => 10, 'weight' => 1.5, 'name' => 'Bag', 'product_id' => 1,
                ])];
            }
        };
    }

    private function action(): CreateLabel
    {
        $carrier = new class ($this->offersLabels) extends AbstractCarrier {
            public function __construct(private readonly bool $offersLabels)
            {
            }

            public function collectRates(\Magento\Quote\Model\Quote\Address\RateRequest $request)
            {
                return false;
            }

            public function isShippingLabelsAvailable()
            {
                return $this->offersLabels;
            }

            public function getContainerTypes(?DataObject $params = null)
            {
                return ['BOX' => 'Box', 'ENV' => 'Envelope'];
            }

            public function getContentTypes(DataObject $params)
            {
                return [];
            }

            public function getDeliveryConfirmationTypes(?DataObject $params = null)
            {
                return [];
            }
        };
        $carriers = new class ($carrier) extends CarrierFactory {
            public function __construct(private readonly AbstractCarrier $carrier)
            {
            }

            public function create($carrierCode, $storeId = null)
            {
                return $this->carrier;
            }
        };
        $contact = new class extends StoreContact {
            public function __construct()
            {
            }

            public function setStoreId(int $storeId): void
            {
            }
        };
        $requests = new class extends HttpFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new class extends Http {
                    private array $values = [];

                    public function __construct()
                    {
                    }

                    public function setParam($key, $value)
                    {
                        $this->values[$key] = $value;
                        return $this;
                    }

                    public function getParam($key, $defaultValue = null)
                    {
                        return $this->values[$key] ?? $defaultValue;
                    }
                };
            }
        };

        return new CreateLabel(
            new FakeOrderRepository($this->order),
            $this->shipments,
            $carriers,
            new PackageBuilder(new StubScopeConfig(['general/locale/weight_unit' => 'kgs'])),
            $this->generator,
            $contact,
            $requests,
            new FakeOnceGuard(),
            $this->orderLock = new FakeOrderLock()
        );
    }
}
