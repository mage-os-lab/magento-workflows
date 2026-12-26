<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Action\Customer;

use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\AssignGroup;
use MageOS\WorkflowsCustomer\Model\Option\CustomerGroupOptionSource;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use PHPUnit\Framework\TestCase;

class AssignGroupTest extends TestCase
{
    private FakeCustomerData $customer;
    private FakeCustomerRepository $repository;

    public function setUp(): void
    {
        $this->customer = new FakeCustomerData(['group_id' => '1']);
        $this->repository = new FakeCustomerRepository($this->customer);
    }

    public function testMovesTheCustomerOnce(): void
    {
        $this->customer->setAddresses([new \stdClass()]);
        $first = $this->action()->execute($this->ctx(), ['group_id' => '2']);
        $again = $this->action()->execute($this->ctx(), ['group_id' => '2']);

        $this->assertSame([
            'previous_group_id' => 1,
            'previous_group_code' => 'General',
            'group_id' => 2,
            'group_code' => 'Wholesale',
        ], $first->getOutput());
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(1, $this->repository->saves);
        $this->assertNull($this->repository->savedProfile->getAddresses());
        $this->assertCount(1, $this->customer->getAddresses());
    }

    public function testMissingAndUnusableGroupsFail(): void
    {
        foreach ([[], ['group_id' => '0'], ['group_id' => '77']] as $config) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method($this->ctx(), $config);
                $this->assertTrue($result->isFailure());
                $this->assertFalse($result->isRetryable());
            }
        }
        $this->assertSame(0, $this->repository->saves);
    }

    public function testVisitorsAreNotOffered(): void
    {
        $this->assertSame(
            [['value' => '1', 'label' => 'General'], ['value' => '2', 'label' => 'Wholesale']],
            $this->action()->getConfigForm()[0]['options']
        );
    }

    public function testOnlyTechnicalProblemsAreRetried(): void
    {
        $this->repository->throwOnWrite = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($this->action()->execute($this->ctx(), ['group_id' => '2'])->isRetryable());

        $this->customer->setGroupId(1);
        $this->repository->throwOnWrite = new LocalizedException(new Phrase('"VAT" is required'));
        $this->assertFalse($this->action()->execute($this->ctx(), ['group_id' => '2'])->isRetryable());
    }

    public function testSimulatingSaysWhatWouldChange(): void
    {
        $result = $this->action()->simulate($this->ctx(), ['group_id' => '2']);

        $this->assertStringContainsString('from the group "General" to "Wholesale"', $result->getOutput()['would']);
        $this->assertSame('1', $this->customer->getGroupId());
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7));
    }

    private function action(): AssignGroup
    {
        $groups = new class implements GroupRepositoryInterface {
            public function getById($id)
            {
                $names = [1 => 'General', 2 => 'Wholesale'];
                return isset($names[$id])
                    ? new DataObject(['id' => $id, 'code' => $names[$id]])
                    : throw NoSuchEntityException::singleField('groupId', $id);
            }

            public function save($group)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList($searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($group)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function deleteById($id)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $options = new class extends CustomerGroupOptionSource {
            public function __construct()
            {
            }

            public function fetch(?string $query = null): array
            {
                return [
                    ['value' => '0', 'label' => 'NOT LOGGED IN'],
                    ['value' => '1', 'label' => 'General'],
                    ['value' => '2', 'label' => 'Wholesale'],
                ];
            }
        };
        return new AssignGroup($this->repository, $groups, $options);
    }
}
