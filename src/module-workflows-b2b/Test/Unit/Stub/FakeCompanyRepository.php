<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Stub;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;

/**
 * Has one company, with the ID 7
 */
class FakeCompanyRepository implements CompanyRepositoryInterface
{
    public int $saves = 0;

    public ?\Exception $throwOnSave = null;

    public function __construct(public ?FakeCompany $company)
    {
    }

    public function save(CompanyInterface $company): CompanyInterface
    {
        if ($this->throwOnSave !== null) {
            throw $this->throwOnSave;
        }
        $this->saves++;
        return $company;
    }

    public function get(int $entityId): CompanyInterface
    {
        return $entityId === 7 && $this->company !== null
            ? $this->company
            : throw new NoSuchEntityException(new Phrase('No such company'));
    }

    public function delete(CompanyInterface $company): bool
    {
        $this->company = null;
        return true;
    }

    public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function deleteById(int $entityId): bool
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
