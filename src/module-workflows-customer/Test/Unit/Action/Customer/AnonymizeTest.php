<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Action\Customer;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\Anonymize;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerNote;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeOpenCarts;
use PHPUnit\Framework\TestCase;

class AnonymizeTest extends TestCase
{
    private const PLACEHOLDER = 'anonymized+7@invalid.example';

    private FakeCustomerData $customer;
    private FakeCustomerRepository $repository;
    private FakeCustomerNote $note;
    private object $scrubber;
    private FakeOpenCarts $carts;

    public function setUp(): void
    {
        $this->customer = new FakeCustomerData([
            'email' => 'jane@example.com',
            'firstname' => 'Jane',
            'taxvat' => 'DE123',
            'addresses' => ['home'],
        ]);
        $this->repository = new FakeCustomerRepository($this->customer);
        $this->note = new FakeCustomerNote();
        $this->note->notes[7] = 'Called';
        $this->carts = new FakeOpenCarts();
        $this->scrubber = new class extends ExecutionPiiScrubber {
            public array $scrubbed = [];
            public ?\Throwable $throw = null;

            public function __construct()
            {
            }

            public function scrubForCustomer(int $customerId, string $email): void
            {
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                $this->scrubbed[] = $email;
            }
        };
    }

    public function testRemovesTheDataEverywhere(): void
    {
        $ctx = $this->ctx();

        $result = $this->action()->execute($ctx, ['confirm' => '1']);

        $this->assertSame(['customer_id' => 7, 'email' => self::PLACEHOLDER], $result->getOutput());
        // '' and not null: Magento ignores null and would keep the old value
        $this->assertSame([
            'email' => self::PLACEHOLDER,
            'firstname' => 'Anonymized',
            'taxvat' => '',
            'addresses' => [],
            'lastname' => 'Customer',
            'dob' => '',
            'gender' => '',
            'middlename' => '',
            'prefix' => '',
            'suffix' => '',
        ], $this->customer->values);
        $this->assertSame(1, $this->repository->saves);
        $this->assertSame('', $this->note->notes[7]);
        $this->assertSame(['jane@example.com'], $this->scrubber->scrubbed);
        $this->assertSame([7], $this->carts->deleted);
        $this->assertStringNotContainsString('jane@example.com', (string)json_encode($ctx->toArray()));
    }

    public function testNothingHappensWithoutConfirmation(): void
    {
        foreach ([[], ['confirm' => false], ['confirm' => 'false'], ['confirm' => '0']] as $config) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method($this->ctx(), $config);
                $this->assertTrue($result->isFailure());
                $this->assertFalse($result->isRetryable());
            }
        }
        $this->assertSame('jane@example.com', $this->customer->getEmail());
        $this->assertSame([], $this->scrubber->scrubbed);
        $this->assertSame([], $this->carts->deleted);
    }

    public function testRunningTwiceSkips(): void
    {
        $this->customer->setEmail('Anonymized+7@Invalid.example');

        $result = $this->action()->execute($this->ctx(), ['confirm' => true]);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertSame(0, $this->repository->saves);
    }

    public function testTheAccountIsKeptUntilStoredRunsAreClean(): void
    {
        $this->scrubber->throw = new \RuntimeException('Lock wait timeout');

        $this->assertTrue($this->action()->execute($this->ctx(), ['confirm' => true])->isRetryable());
        $this->assertSame('jane@example.com', $this->customer->getEmail());
    }

    public function testADatabaseProblemIsRetriedAndSimulatingChangesNothing(): void
    {
        $this->assertTrue($this->action()->simulate($this->ctx(), ['confirm' => true])->isSuccess());
        $this->assertSame('Jane', $this->customer->getFirstname());

        $this->repository->throwOnWrite = new \RuntimeException('Deadlock found');
        $this->assertTrue($this->action()->execute($this->ctx(), ['confirm' => true])->isRetryable());
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(
            new WorkflowExecutionStub(entityId: 7),
            ['email' => 'jane@example.com'],
            ['mail' => ['to' => 'jane@example.com']]
        );
    }

    private function action(): Anonymize
    {
        return new Anonymize($this->repository, $this->note, $this->scrubber, $this->carts);
    }
}
