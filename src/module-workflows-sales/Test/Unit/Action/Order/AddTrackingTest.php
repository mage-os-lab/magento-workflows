<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\DataObject;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order\Shipment\TrackFactory;
use Magento\Shipping\Model\Config;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\AddTracking;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class AddTrackingTest extends TestCase
{
    private FakeOrder $order;
    private object $shipments;
    private bool $brokenCarrier = false;

    public function setUp(): void
    {
        $this->order = new FakeOrder();
        $this->order->shipments = [501 => $this->shipment(501), 500 => $this->shipment(500)];
        $this->shipments = new class implements ShipmentRepositoryInterface {
            /** @var object[] */
            public array $saved = [];
            public ?\Throwable $throwOnSave = null;

            public function save($entity)
            {
                if ($this->throwOnSave !== null) {
                    throw $this->throwOnSave;
                }
                return $this->saved[] = $entity;
            }

            public function create()
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function get($id)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList($searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($entity)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
    }

    public function testAddsTheNumberToTheLatestShipmentOnce(): void
    {
        $config = ['carrier_code' => 'ups', 'track_number' => '1Z999'];

        $first = $this->action()->execute($this->ctx(), $config);
        $again = $this->action()->execute($this->ctx(), $config);

        $this->assertSame(
            ['shipment_id' => 501, 'carrier_code' => 'ups', 'track_number' => '1Z999', 'title' => 'UPS'],
            $first->getOutput()
        );
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame([$this->order->shipments[501]], $this->shipments->saved);
        $this->assertSame('UPS', $this->order->shipments[501]->getAllTracks()[0]->getTitle());
    }

    public function testUsesTheShipmentThatStartedTheWorkflow(): void
    {
        $result = $this->action()->execute(
            $this->ctx(['shipment' => ['entity_id' => '500']]),
            ['carrier_code' => 'custom', 'track_number' => 'A1', 'title' => 'Bike courier']
        );

        $this->assertSame(500, $result->getOutput()['shipment_id']);
        $this->assertSame('Bike courier', $result->getOutput()['title']);
    }

    public function testAnOrderWithoutShipmentFailsForGood(): void
    {
        $this->order->shipments = [];
        foreach (['execute', 'simulate'] as $method) {
            $result = $this->action()->$method($this->ctx(), ['carrier_code' => 'ups', 'track_number' => '1Z999']);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString('no shipment', (string)$result->getError());
        }
    }

    public function testCarrierAndNumberAreRequired(): void
    {
        $this->assertTrue($this->action()->execute($this->ctx(), ['track_number' => '1Z999'])->isFailure());
        $this->assertTrue($this->action()->execute($this->ctx(), ['carrier_code' => 'ups'])->isFailure());
        $this->assertSame([], $this->shipments->saved);
    }

    public function testADatabaseProblemIsRetriedAndSimulatingChangesNothing(): void
    {
        $config = ['carrier_code' => 'ups', 'track_number' => '1Z999'];
        $this->assertTrue($this->action()->simulate($this->ctx(), $config)->isSuccess());
        $this->assertSame([], $this->shipments->saved);

        $this->shipments->throwOnSave = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($this->action()->execute($this->ctx(), $config)->isRetryable());
    }

    public function testOffersCarriersWithTrackingAndSurvivesABrokenOne(): void
    {
        $offered = fn (): array => array_column($this->action()->getConfigForm()[0]['options'], 'label', 'value');
        $this->assertSame(['custom' => 'Other carrier', 'ups' => 'UPS'], $offered());

        $this->brokenCarrier = true;
        $this->assertSame(['custom' => 'Other carrier'], $offered());
    }

    private function action(): AddTracking
    {
        $trackFactory = new class extends TrackFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new DataObject();
            }
        };
        $config = new class ($this->brokenCarrier) extends Config {
            public function __construct(private readonly bool $broken)
            {
            }

            public function getAllCarriers($store = null)
            {
                if ($this->broken) {
                    throw new \Error('Class not found');
                }
                return ['ups' => $this->carrier('UPS', true), 'flatrate' => $this->carrier('Flat Rate', false)];
            }

            private function carrier(string $title, bool $tracking): object
            {
                return new class ($title, $tracking) {
                    public function __construct(private readonly string $title, private readonly bool $tracking)
                    {
                    }

                    public function isTrackingAvailable(): bool
                    {
                        return $this->tracking;
                    }

                    public function getConfigData($field)
                    {
                        return $field === 'title' ? $this->title : null;
                    }
                };
            }
        };
        return new AddTracking(new FakeOrderRepository($this->order), $trackFactory, $this->shipments, $config);
    }

    private function shipment(int $id): object
    {
        return new class ($id) {
            private array $tracks = [];

            public function __construct(private readonly int $id)
            {
            }

            public function getEntityId(): int
            {
                return $this->id;
            }

            public function addTrack($track): void
            {
                $this->tracks[] = $track;
            }

            public function getAllTracks(): array
            {
                return $this->tracks;
            }
        };
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }
}
