<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Stub;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MageOS\RMA\Api\Data\RMAInterface;
use MageOS\RMA\Api\Data\RMASearchResultsInterface;
use MageOS\RMA\Api\RMARepositoryInterface;

class FakeReturnRepository implements RMARepositoryInterface
{
    public int $saves = 0;

    public ?\Exception $throwOnSave = null;

    /**
     * @param array<int, FakeReturn> $returns by ID
     */
    public function __construct(private readonly array $returns)
    {
    }

    public function get(int $entityId): RMAInterface
    {
        return $this->returns[$entityId] ?? throw new NoSuchEntityException(new Phrase('No such return'));
    }

    public function save(RMAInterface $rma): RMAInterface
    {
        if ($this->throwOnSave !== null) {
            throw $this->throwOnSave;
        }
        $this->saves++;
        return $rma;
    }

    public function getByIncrementId(string $incrementId): RMAInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function delete(RMAInterface $rma): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteById(int $entityId): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getList(SearchCriteriaInterface $searchCriteria): RMASearchResultsInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
