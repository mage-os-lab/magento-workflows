<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Unit\Stub;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Newsletter\Model\Subscriber;
use MageOS\WorkflowsNewsletter\Model\Subscriptions;

/**
 * One subscription (or none), and a log of what was done to it.
 */
class FakeSubscriptions extends Subscriptions
{
    /** @var string[] */
    public array $log = [];
    public ?\Throwable $throw = null;

    public function __construct(private int $status = 0, private readonly int $statusAfterSubscribe = 1)
    {
    }

    public function find(CustomerInterface $customer, int $storeId): ?Subscriber
    {
        return $this->status === 0 ? null : new FakeSubscriber(['subscriber_status' => $this->status]);
    }

    public function subscribe(CustomerInterface $customer, int $storeId): Subscriber
    {
        $this->record('subscribe in store ' . $storeId);
        $this->status = $this->statusAfterSubscribe;
        return new FakeSubscriber(['subscriber_status' => $this->status]);
    }

    public function unsubscribe(CustomerInterface $customer, Subscriber $subscriber): void
    {
        $this->record('unsubscribe');
        $this->status = Subscriber::STATUS_UNSUBSCRIBED;
    }

    public function forget(CustomerInterface $customer, string $placeholder): void
    {
        $this->record('forget ' . $placeholder);
    }

    public function storeId(CustomerInterface $customer, int $storeId): int
    {
        return $storeId ?: 5;
    }

    private function record(string $what): void
    {
        if ($this->throw !== null) {
            throw $this->throw;
        }
        $this->log[] = $what;
    }
}
