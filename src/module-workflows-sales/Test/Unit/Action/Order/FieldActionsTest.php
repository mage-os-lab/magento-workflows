<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\ClearField;
use MageOS\WorkflowsSales\Action\Order\SetField;
use MageOS\WorkflowsSales\Model\OrderFields;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

/**
 * order.set_field and order.clear_field
 */
class FieldActionsTest extends TestCase
{
    public function testOnlyListedFieldsCanBeChanged(): void
    {
        $repository = new FakeOrderRepository(new FakeOrder(['grand_total' => '10.0000']));

        foreach ([new SetField($repository, $this->fields()), new ClearField($repository, $this->fields())] as $action) {
            foreach (['execute', 'simulate'] as $method) {
                foreach ([['field' => 'grand_total', 'value' => '1'], ['value' => '1']] as $config) {
                    $result = $action->$method($this->ctx(), $config);
                    $this->assertTrue($result->isFailure());
                    $this->assertFalse($result->isRetryable());
                }
            }
        }
        $this->assertSame(0, $repository->saves);
    }

    public function testTheShippedListContainsNoAmountsOrAddresses(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
        $items = $xml->xpath('//type[@name="MageOS\WorkflowsSales\Model\OrderFields"]//argument[@name="fields"]/item');
        $codes = array_map(static fn ($item): string => (string)$item['name'], $items);

        $this->assertSame(['customer_note', 'shipping_description', 'ext_order_id', 'ext_customer_id'], $codes);
    }

    public function testSetsTheNoteAndMakesItAppearInEmails(): void
    {
        $order = new FakeOrder(['customer_note' => 'Old', 'customer_note_notify' => 0]);
        $repository = new FakeOrderRepository($order);
        $action = new SetField($repository, $this->fields());

        $result = $action->execute($this->ctx(), ['field' => 'customer_note', 'value' => ' New ']);

        $this->assertSame('New', $order->getData('customer_note'));
        $this->assertSame(1, $order->getData('customer_note_notify'));
        $this->assertSame('Old', $result->getOutput()['previous_value']);

        $this->assertSkipped($action->execute($this->ctx(), ['field' => 'customer_note', 'value' => 'New']));
        $this->assertSkipped($action->execute($this->ctx(), ['field' => 'customer_note', 'value' => '']));
        $this->assertSame(1, $repository->saves);
    }

    public function testATextThatDoesNotFitFails(): void
    {
        $repository = new FakeOrderRepository(new FakeOrder());
        $action = new SetField($repository, $this->fields());

        $result = $action->execute($this->ctx(), ['field' => 'ext_order_id', 'value' => str_repeat('ä', 33)]);

        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('32', (string)$result->getError());
        $this->assertTrue(
            $action->execute($this->ctx(), ['field' => 'ext_order_id', 'value' => str_repeat('ä', 32)])->isSuccess()
        );
    }

    public function testClears(): void
    {
        $order = new FakeOrder(['ext_order_id' => 'A-1']);
        $repository = new FakeOrderRepository($order);
        $action = new ClearField($repository, $this->fields());

        $result = $action->execute($this->ctx(), ['field' => 'ext_order_id']);

        $this->assertNull($order->getData('ext_order_id'));
        $this->assertSame('A-1', $result->getOutput()['previous_value']);
        $this->assertSkipped($action->execute($this->ctx(), ['field' => 'ext_order_id']));
        $this->assertSame(1, $repository->saves);
    }

    private function assertSkipped(ActionResultInterface $result): void
    {
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
    }

    private function fields(): OrderFields
    {
        return new class (['customer_note' => 'Note', 'ext_order_id' => 'Other number']) extends OrderFields {
            public function getMaxLength(Order $order, string $code): ?int
            {
                return $code === 'ext_order_id' ? 32 : null;
            }
        };
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42));
    }
}
