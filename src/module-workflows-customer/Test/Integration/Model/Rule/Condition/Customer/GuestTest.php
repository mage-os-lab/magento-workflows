<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Rule\Condition\Customer;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Attribute;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Combine;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute as OrderAttribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Combine as OrderCombine;
use PHPUnit\Framework\TestCase;

/**
 * Conditions about the customer of an order without an account
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class GuestTest extends TestCase
{
    private Order $order;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->order = $objectManager->get(OrderFactory::class)->create()->loadByIncrementId('100000001');
        $db = $objectManager->get(ResourceConnection::class)->getConnection('sales');
        $table = $db->getTableName('sales_order');
        $db->update($table, [
            'customer_id' => null, 'customer_group_id' => null, 'customer_is_guest' => 1,
            'customer_email' => 'guest@example.com', 'base_grand_total' => 50,
        ], ['entity_id = ?' => $this->order->getId()]);
        foreach (['complete' => 'guest@example.com', 'canceled' => 'guest@example.com', 'new' => 'other@example.com'] as $state => $email) {
            $db->insert($table, ['state' => $state, 'customer_email' => $email, 'base_grand_total' => 30]);
        }
    }

    public function testCountsTheOrdersOfAGuestByEmail(): void
    {
        $this->assertSame(
            [true, '2, found by the email address of the guest'],
            $this->check($this->ofCustomer('orders_count', '==', '2'))
        );
        $this->assertSame(
            [false, '2, found by the email address of the guest'],
            $this->check($this->ofCustomer('orders_count', '==', '3'))
        );
        $this->assertTrue($this->check($this->ofCustomer('lifetime_sales', '==', '80'))[0]);
        $this->assertSame([true, 'guest@example.com'], $this->check($this->ofCustomer('email', '{}', 'guest')));
        $this->assertTrue($this->check($this->ofCustomer('group_id', '==', '0'))[0]);
    }

    public function testWhatOnlyAnAccountHasNeverMatches(): void
    {
        foreach (['==', '!='] as $operator) {
            $this->assertSame(
                [false, 'a guest without an account'],
                $this->check($this->ofCustomer('gender', $operator, '1'))
            );
        }
    }

    public function testAnOrderWithoutAGroupIsFromAGuest(): void
    {
        $this->assertTrue($this->check([
            'type' => OrderAttribute::class, 'attribute' => 'customer_group_id', 'operator' => '==', 'value' => '0',
        ])[0]);
    }

    /**
     * @param array<string, mixed> $condition
     * @return array{0: bool, 1: ?string} whether it matches, and what was found
     */
    private function check(array $condition): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $execution = $objectManager->create(WorkflowExecution::class);
        $execution->setEntityId((int) $this->order->getId());
        $evaluator = $objectManager->get(ConditionEvaluator::class);
        $matches = $evaluator->evaluateSerialized(
            (string) json_encode([
                'type' => OrderCombine::class, 'aggregator' => 'all', 'value' => '1', 'conditions' => [$condition],
            ]),
            'sales_order',
            new ExecutionContext($execution, [], [], []),
            true
        );
        return [$matches, $evaluator->getChecks()[0]['actual']];
    }

    /**
     * @return array<string, mixed>
     */
    private function ofCustomer(string $attribute, string $operator, string $value): array
    {
        return ['type' => Combine::class, 'aggregator' => 'all', 'value' => '1', 'conditions' => [[
            'type' => Attribute::class, 'attribute' => $attribute, 'operator' => $operator, 'value' => $value,
        ]]];
    }
}
