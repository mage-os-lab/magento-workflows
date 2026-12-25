<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Unit\Model;

use Magento\Newsletter\Model\CustomerSubscriberCache;
use Magento\Newsletter\Model\ResourceModel\Subscriber\CollectionFactory;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriptionManagerInterface;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerData;
use MageOS\WorkflowsNewsletter\Model\Subscriptions;
use PHPUnit\Framework\TestCase;

class SubscriptionsTest extends TestCase
{
    /** @var object[] */
    private array $rows = [];
    /** @var int[] stores Magento was asked to unsubscribe */
    private array $unsubscribed = [];

    public function testOnlySubscribedCustomersGetMagentosGoodbye(): void
    {
        $customer = new FakeCustomerData(['id' => 7, 'email' => 'jane@example.com']);
        $subscribed = $this->row(7, Subscriber::STATUS_SUBSCRIBED);
        $waiting = $this->row(7, Subscriber::STATUS_NOT_ACTIVE);
        $ended = $this->row(7, Subscriber::STATUS_UNSUBSCRIBED);

        foreach ([$subscribed, $waiting, $ended] as $subscriber) {
            $this->subscriptions()->unsubscribe($customer, $subscriber);
        }

        $this->assertSame([1], $this->unsubscribed);
        $this->assertSame([0, 1, 0], [$subscribed->saves, $waiting->saves, $ended->saves]);
        $this->assertSame(Subscriber::STATUS_UNSUBSCRIBED, $waiting->getSubscriberStatus());
    }

    public function testForgetsAllSubscriptionsOfTheCustomerButNotThoseOfAnotherAccount(): void
    {
        $own = $this->row(7, Subscriber::STATUS_SUBSCRIBED);
        $asGuest = $this->row(0, Subscriber::STATUS_NOT_ACTIVE);
        $other = $this->row(8, Subscriber::STATUS_SUBSCRIBED);
        $this->rows = [$own, $asGuest, $other];
        $customer = new FakeCustomerData(['id' => 7, 'email' => 'jane@example.com']);

        $this->subscriptions()->forget($customer, 'gone@invalid.example');

        foreach ([$own, $asGuest] as $subscriber) {
            $this->assertSame('gone@invalid.example', $subscriber->values['email']);
            $this->assertSame(Subscriber::STATUS_UNSUBSCRIBED, $subscriber->getSubscriberStatus());
        }
        $this->assertSame(0, $other->saves);
        $this->assertSame([], $this->unsubscribed, 'nobody gets an email anymore');
    }

    public function testUsesTheStoreOfTheWorkflowThenTheOneOfTheCustomer(): void
    {
        $customer = new FakeCustomerData(['store_id' => '4']);

        $this->assertSame(3, $this->subscriptions()->storeId($customer, 3));
        $this->assertSame(4, $this->subscriptions()->storeId($customer, 0));
    }

    private function row(int $customerId, int $status): object
    {
        return new class (['customer_id' => $customerId, 'status' => $status]) extends Subscriber {
            public int $saves = 0;

            public function __construct(public array $values)
            {
            }

            public function getCustomerId()
            {
                return $this->values['customer_id'];
            }

            public function getStoreId()
            {
                return 1;
            }

            public function getSubscriberStatus()
            {
                return $this->values['status'];
            }

            public function setSubscriberStatus($status)
            {
                $this->values['status'] = $status;
                return $this;
            }

            public function setSubscriberEmail($email)
            {
                $this->values['email'] = $email;
                return $this;
            }

            public function save()
            {
                $this->saves++;
                return $this;
            }
        };
    }

    private function subscriptions(): Subscriptions
    {
        $manager = new class ($this->unsubscribed) implements SubscriptionManagerInterface {
            public function __construct(private array &$unsubscribed)
            {
            }

            public function unsubscribeCustomer(int $customerId, int $storeId): Subscriber
            {
                $this->unsubscribed[] = $storeId;
                return new class extends Subscriber {
                    public function __construct()
                    {
                    }
                };
            }

            public function subscribeCustomer(int $customerId, int $storeId): Subscriber
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function subscribe(string $email, int $storeId): Subscriber
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function unsubscribe(string $email, int $storeId, string $confirmCode): Subscriber
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $collections = new class ($this->rows) extends CollectionFactory {
            public function __construct(private readonly array $rows)
            {
            }

            public function create(array $data = [])
            {
                return new class ($this->rows) {
                    public function __construct(private readonly array $rows)
                    {
                    }

                    public function addFieldToFilter($field, $condition)
                    {
                        return $this;
                    }

                    public function getItems(): array
                    {
                        return $this->rows;
                    }
                };
            }
        };
        return new Subscriptions($manager, $collections, new StubStoreManager(), new CustomerSubscriberCache());
    }
}
