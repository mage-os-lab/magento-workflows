<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Holds one customer (or none) and records what happens to it.
 */
class FakeCustomerRepository implements CustomerRepositoryInterface
{
    public int $saves = 0;
    public ?object $savedProfile = null;
    /** @var int[] */
    public array $deleted = [];
    public ?\Throwable $throwOnWrite = null;
    /** @var callable|null runs inside deleteById() */
    public $onDelete;

    public function __construct(public ?object $customer = null)
    {
    }

    public function getById($customerId)
    {
        return $this->customer ?? throw NoSuchEntityException::singleField('customerId', $customerId);
    }

    public function save($customer, $passwordHash = null)
    {
        if ($this->throwOnWrite !== null) {
            throw $this->throwOnWrite;
        }
        $this->saves++;
        $this->savedProfile = $customer;
        return $customer;
    }

    public function deleteById($customerId)
    {
        if ($this->throwOnWrite !== null) {
            throw $this->throwOnWrite;
        }
        if ($this->onDelete !== null) {
            ($this->onDelete)();
        }
        $this->deleted[] = (int)$customerId;
        $this->customer = null;
        return true;
    }

    public function get($email, $websiteId = null)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getList($searchCriteria)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete($customer)
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
