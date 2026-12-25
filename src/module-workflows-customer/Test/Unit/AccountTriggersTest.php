<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit;

use Magento\Customer\Model\AuthenticationInterface;
use Magento\Customer\Model\Customer;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\WorkflowsCustomer\Observer\CustomerConfirmedObserver;
use MageOS\WorkflowsCustomer\Observer\CustomerDeletedObserver;
use MageOS\WorkflowsCustomer\Plugin\CustomerLockedPlugin;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRegistry;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class AccountTriggersTest extends TestCase
{
    private RecordingEventPublisher $publisher;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
    }

    private function customer(array $data, array $origData = []): Observer
    {
        $customer = new class ($data, $origData) extends Customer {
            public function __construct(private readonly array $values, private readonly array $origValues)
            {
            }

            public function getId()
            {
                return 7;
            }

            public function getStoreId()
            {
                return 3;
            }

            public function getData($key = '', $index = null)
            {
                return $this->values[$key] ?? null;
            }

            public function getOrigData($key = null)
            {
                return $this->origValues[$key] ?? null;
            }
        };
        return new Observer(['event' => new Event(['customer' => $customer, 'data_object' => $customer])]);
    }

    public function testConfirmingTheEmailAddressIsPublished(): void
    {
        $observer = new CustomerConfirmedObserver($this->publisher);
        $observer->execute($this->customer(['confirmation' => 'abc']));
        $observer->execute($this->customer(['confirmation' => 'abc'], ['confirmation' => 'abc']));
        $observer->execute($this->customer([]));
        $this->assertSame([], $this->publisher->published);

        $observer->execute($this->customer([], ['confirmation' => 'abc']));
        $this->assertSame(
            [['event' => 'customer.confirmed', 'data' => ['entity_id' => 7, 'store_id' => 3]]],
            $this->publisher->published
        );
    }

    public function testDeletedCustomerHasNoPersonalData(): void
    {
        (new CustomerDeletedObserver($this->publisher))->execute($this->customer([
            'email' => 'jane@example.com',
            'firstname' => 'Jane',
            'group_id' => '2',
            'website_id' => '1',
            'created_at' => '2025-03-01 12:00:00',
        ]));

        $this->assertSame([[
            'event' => 'customer.deleted',
            'data' => [
                'entity_id' => 7,
                'customer_id' => 7,
                'group_id' => 2,
                'website_id' => 1,
                'registered_at' => '2025-03-01 12:00:00',
                'store_id' => 3,
            ],
        ]], $this->publisher->published);
    }

    public function testOnlyTheFailureThatLocksTheAccountIsPublished(): void
    {
        $registry = new FakeCustomerRegistry();
        $plugin = new CustomerLockedPlugin($this->publisher, $registry);
        $authentication = new class implements AuthenticationInterface {
            public function processAuthenticationFailure($customerId)
            {
            }

            public function unlock($customerId)
            {
            }

            public function isLocked($customerId)
            {
            }

            public function authenticate($customerId, $password)
            {
            }
        };
        $future = gmdate('Y-m-d H:i:s', time() + 600);
        // An old lock that is over, the lock, a failure while locked
        foreach ([null, '2020-01-01 00:00:00', $future, $future] as $failures => $lockExpires) {
            $plugin->aroundProcessAuthenticationFailure(
                $authentication,
                static function () use ($registry, $failures, $lockExpires): void {
                    $registry->secureData->setData(['failures_num' => $failures, 'lock_expires' => $lockExpires]);
                },
                7
            );
        }

        $this->assertSame([[
            'event' => 'customer.locked',
            'data' => ['entity_id' => 7, 'failed_logins' => 2, 'locked_until' => $future, 'store_id' => 3],
        ]], $this->publisher->published);
    }
}
