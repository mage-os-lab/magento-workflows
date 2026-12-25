<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Sales\Api\ShipmentRepositoryInterface;

/**
 * Every shipment left from the same source.
 */
class FakeShipmentRepository implements ShipmentRepositoryInterface
{
    /** @var int[] */
    public array $saved = [];

    public function __construct(private readonly string $sourceCode = '')
    {
    }

    public function get($id)
    {
        return new class ($this->sourceCode) {
            public function __construct(private readonly string $sourceCode)
            {
            }

            public function getExtensionAttributes(): self
            {
                return $this;
            }

            public function getSourceCode(): string
            {
                return $this->sourceCode;
            }
        };
    }

    public function save($entity)
    {
        $this->saved[] = $entity->getEntityId();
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

    public function create()
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
