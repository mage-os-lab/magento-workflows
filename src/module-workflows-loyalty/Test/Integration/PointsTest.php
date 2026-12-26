<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use MageOS\Loyalty\Model\Points;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Points start workflows, and workflows give and take points
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PointsTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('MageOS_Loyalty');
        $this->holdQueue();
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testNewPointsStartAWorkflowThatAddsABonus(): void
    {
        $id = $this->workflow('loyalty.points_added', 'customer', [
            ['loyalty.change_points', ['mode' => 'add', 'points' => '50', 'comment' => '{{ trigger.points_added }}']],
        ], $this->condition('MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer', 'loyalty_points', '>=', '100'));
        $points = $this->points();

        $points->add(1, 40, Points::EARN, ['order_number' => 'A1']);
        $this->work();
        self::assertSame(['skipped'], array_column($this->runs($id), 'status'));

        $points->add(1, 60, Points::EARN, ['order_number' => 'A2']);
        $points->add(1, 60, Points::EARN, ['order_number' => 'A2']);
        $points->add(1, 5, Points::RETURN, ['order_number' => 'A3']);
        $this->work();
        self::assertSame(['skipped', 'complete'], array_column($this->runs($id), 'status'));
        self::assertSame(['points' => 50, 'balance' => 155], $this->runs($id)[1]['output']);
        self::assertSame(155, $points->getBalance(1));
        self::assertContains(
            '60',
            $this->db()->fetchCol('SELECT comment FROM ' . $this->table('mageos_loyalty_points'))
        );
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testNobodyGetsBelowZero(): void
    {
        $id = $this->workflow('loyalty.points_added', 'customer', [
            ['loyalty.change_points', ['mode' => 'remove', 'points' => '30', 'comment' => 'Fee']],
            ['customer.assign_group', ['group_id' => '2']],
        ]);
        $this->points()->add(1, 20, Points::EARN);
        $this->work();

        $run = $this->onlyRun($id);
        self::assertSame(['failed', ['failed']], [$run['status'], $run['steps']]);
        self::assertStringContainsString('only 20 points', $run['error']);
        self::assertSame(20, $this->points()->getBalance(1));
        $customer = $this->om()->get(CustomerRepositoryInterface::class)->getById(1);
        self::assertSame(1, (int) $customer->getGroupId(), 'The step after it didn\'t run');
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testAGuestHasNoPoints(): void
    {
        $order = $this->seededOrder();
        $order->setCustomerId(null)->setCustomerIsGuest(1)->save();
        $id = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['loyalty.change_points', ['mode' => 'add', 'points' => '10', 'comment' => 'Thanks']],
        ]);
        $order->addCommentToStatusHistory('Go');
        $order->save();
        $this->work();

        self::assertSame(['complete', ['skipped']], [$this->onlyRun($id)['status'], $this->onlyRun($id)['steps']]);
    }

    private function points(): Points
    {
        return $this->om()->get(Points::class);
    }
}
