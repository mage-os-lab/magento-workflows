<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Holds one order (or none) and counts the saves.
 */
class FakeOrderRepository implements OrderRepositoryInterface
{
    public int $saves = 0;
    public ?\Throwable $throwOnSave = null;

    public function __construct(public readonly ?object $order = null)
    {
    }

    public function get($id)
    {
        return $this->order ?? throw NoSuchEntityException::singleField('orderId', $id);
    }

    public function save($entity)
    {
        if ($this->throwOnSave !== null) {
            throw $this->throwOnSave;
        }
        $this->saves++;
        return $entity;
    }

    public function getList($searchCriteria)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete($entity)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteById($id)
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
