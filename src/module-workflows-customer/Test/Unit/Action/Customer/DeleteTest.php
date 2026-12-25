<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Action\Customer;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Registry;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\Delete;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeOpenCarts;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class DeleteTest extends TestCase
{
    private const CUSTOMER_ID = 7;

    private FakeOpenCarts $carts;

    public function setUp(): void
    {
        $this->carts = new FakeOpenCarts();
    }

    public function testNothingHappensWithoutConfirmation(): void
    {
        foreach ([[], ['confirm' => ''], ['confirm' => '0'], ['confirm' => 'maybe']] as $config) {
            $repository = new FakeCustomerRepository(new FakeCustomerData(['email' => 'jane@example.com']));
            $action = $this->action($repository, new Registry());

            foreach ([$action->execute($this->ctx(), $config), $action->simulate($this->ctx(), $config)] as $result) {
                $this->assertTrue($result->isFailure());
                $this->assertFalse($result->isRetryable());
            }
            $this->assertSame([], $repository->deleted);
        }
    }

    public function testCustomersWithOrdersAreKeptByDefault(): void
    {
        $repository = new FakeCustomerRepository(new FakeCustomerData(['email' => 'jane@example.com']));
        $action = $this->action($repository, new Registry(), 3);

        $result = $action->execute($this->ctx(), ['confirm' => '1']);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertSame([], $repository->deleted);
        $this->assertSame([], $this->carts->deleted);

        $result = $action->execute($this->ctx(), ['confirm' => '1', 'keep_with_orders' => '0']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([self::CUSTOMER_ID], $repository->deleted);
        $this->assertSame([self::CUSTOMER_ID], $this->carts->deleted, 'or "Cart Abandoned" emails them');
    }

    public function testDeletesInsideASecureAreaAndForgetsTheCustomersData(): void
    {
        $registry = new Registry();
        $repository = new FakeCustomerRepository(new FakeCustomerData(['email' => 'jane@example.com']));
        $secure = null;
        $repository->onDelete = static function () use ($registry, &$secure): void {
            $secure = $registry->registry('isSecureArea');
        };
        $ctx = $this->ctx();

        $result = $this->action($repository, $registry)->execute($ctx, ['confirm' => true]);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($secure);
        $this->assertNull($registry->registry('isSecureArea'), 'the permission must not outlive the action');
        $this->assertStringNotContainsString('jane@example.com', (string)json_encode($ctx->toArray()));
        $this->assertArrayHasKey('mail', $ctx->getSteps());
    }

    /**
     * "Find customers", then delete each: the next items and later steps still need the rest.
     */
    public function testInALoopOnlyTheDeletedCustomerIsForgotten(): void
    {
        $ctx = new ExecutionContext(
            new WorkflowExecutionStub(entityId: 9),
            ['email' => 'boss@example.com'],
            ['find' => ['count' => 2, 'items' => [
                ['email' => 'jane@example.com', 'firstname' => 'Jane'],
                ['email' => 'joe@example.com', 'firstname' => 'Joe'],
            ]]]
        );
        $ctx->enterItem(0, ['email' => 'jane@example.com']);
        $action = $this->action(
            new FakeCustomerRepository(new FakeCustomerData(['email' => 'jane@example.com'])),
            new Registry()
        );

        $this->assertTrue($action->execute($ctx, ['confirm' => true])->isSuccess());

        $this->assertSame(['email' => 'boss@example.com'], $ctx->getTrigger());
        $find = $ctx->getSteps()['find'];
        $this->assertSame(2, $find['count']);
        $this->assertSame(['email' => 'joe@example.com', 'firstname' => 'Joe'], $find['items'][1]);
        $this->assertStringNotContainsString('Jane', (string)json_encode($find));
    }

    public function testRunningTwiceSkips(): void
    {
        $result = $this->action(new FakeCustomerRepository(), new Registry())
            ->execute($this->ctx(), ['confirm' => true]);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
    }

    public function testADatabaseProblemIsRetriedAndLeavesTheSecureArea(): void
    {
        $registry = new Registry();
        $repository = new FakeCustomerRepository(new FakeCustomerData(['email' => 'jane@example.com']));
        $repository->throwOnWrite = new \RuntimeException('Deadlock');

        $result = $this->action($repository, $registry)->execute($this->ctx(), ['confirm' => true]);

        $this->assertTrue($result->isRetryable());
        $this->assertNull($registry->registry('isSecureArea'));
    }

    public function testHasItsOwnPermission(): void
    {
        $action = $this->action(new FakeCustomerRepository(), new Registry());

        $this->assertSame('MageOS_Workflows::action_customer_delete', $action->getAclResource());
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(
            new WorkflowExecutionStub(entityId: self::CUSTOMER_ID),
            ['email' => 'jane@example.com'],
            ['mail' => ['to' => 'jane@example.com']]
        );
    }

    private function action(FakeCustomerRepository $repository, Registry $registry, int $orders = 0): Delete
    {
        $orderRepository = new class ($orders) implements OrderRepositoryInterface {
            public function __construct(private readonly int $orders)
            {
            }

            public function getList($searchCriteria)
            {
                return new class ($this->orders) {
                    public function __construct(private readonly int $orders)
                    {
                    }

                    public function getTotalCount(): int
                    {
                        return $this->orders;
                    }
                };
            }

            public function get($id)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($entity)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function save($entity)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function deleteById($id)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $criteria = new class extends SearchCriteriaBuilder {
            public function __construct()
            {
            }

            public function addFilter($field, $value, $conditionType = 'eq')
            {
                return $this;
            }

            public function setPageSize($size)
            {
                return $this;
            }

            public function create()
            {
                return new \stdClass();
            }
        };
        $connection = new class extends ResourceConnection {
            public function __construct()
            {
            }
        };

        return new Delete(
            $repository,
            $orderRepository,
            $criteria,
            $registry,
            new ExecutionPiiScrubber($connection, new NullLogger()),
            $this->carts
        );
    }
}
