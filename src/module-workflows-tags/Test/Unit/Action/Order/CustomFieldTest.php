<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Tags\Api\Data\OrderFieldInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Model\OrderField;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use MageOS\WorkflowsTags\Action\Order\ClearCustomField;
use MageOS\WorkflowsTags\Action\Order\SetCustomField;
use PHPUnit\Framework\TestCase;

class CustomFieldTest extends TestCase
{
    private const SET = ['name' => ' Invoice number ', 'value' => ' RE-1 '];

    private object $fields;
    private SetCustomField $set;
    private ClearCustomField $clear;

    public function setUp(): void
    {
        $this->fields = new class implements OrderFieldManagementInterface {
            /** @var array<int, array<string, string>> */
            public array $values = [];
            public ?\Exception $error = null;

            public function getList(int $orderId): array
            {
                return [];
            }

            public function set(int $orderId, string $name, string $value): OrderFieldInterface
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
                $this->values[$orderId][$name] = $value;
                return new OrderField($name, $name, $value);
            }

            public function remove(int $orderId, string $name): bool
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
                $isKnown = isset($this->values[$orderId][$name]);
                unset($this->values[$orderId][$name]);
                return $isKnown;
            }
        };
        $this->set = new SetCustomField(new FakeOrderRepository(), $this->fields);
        $this->clear = new ClearCustomField(new FakeOrderRepository(), $this->fields);
    }

    public function testSetsAndClearsAField(): void
    {
        $result = $this->set->execute($this->ctx(), self::SET);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('RE-1', $result->getOutput()['value']);
        $this->assertSame([7 => ['Invoice number' => 'RE-1']], $this->fields->values);

        $this->assertTrue($this->clear->execute($this->ctx(), self::SET)->isSuccess());
        $this->assertSame([7 => []], $this->fields->values);
        $this->assertSame('skipped', $this->clear->execute($this->ctx(), self::SET)->getStatus());
    }

    public function testAnEmptyVariableNeverStoresAnEmptyField(): void
    {
        foreach ([['value' => ' '] + self::SET, ['name' => ''] + self::SET] as $config) {
            $result = $this->set->execute($this->ctx(), $config);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertTrue($this->clear->execute($this->ctx(), [])->isFailure());
        $this->assertSame([], $this->fields->values);
    }

    public function testTriesAgainOnlyWhatCanWorkTheNextTime(): void
    {
        $this->fields->error = new LocalizedException(__('An order can have up to 50 custom fields.'));
        foreach ([$this->set, $this->clear] as $action) {
            $result = $action->execute($this->ctx(), self::SET);
            $this->assertSame('An order can have up to 50 custom fields.', $result->getError());
            $this->assertFalse($result->isRetryable());
        }

        $this->fields->error = new \RuntimeException('Lock wait timeout exceeded');
        foreach ([$this->set, $this->clear] as $action) {
            $this->assertTrue($action->execute($this->ctx(), self::SET)->isRetryable());
        }
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7), [], [], ['entity_type' => 'sales_order']);
    }
}
