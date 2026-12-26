<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\ReportingInterface;
use Magento\Framework\Api\Search\SearchCriteriaBuilder;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;

/**
 * The search box searches parts of words. Its default needs a fulltext index and finds whole words only.
 */
class ListingDataProvider extends DataProvider
{
    /**
     * @param string $name
     * @param string $primaryFieldName
     * @param string $requestFieldName
     * @param mixed[] $meta
     * @param mixed[] $data
     */
    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        ReportingInterface $reporting,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        RequestInterface $request,
        FilterBuilder $filterBuilder,
        private readonly AuthorizationInterface $authorization,
        array $meta = [],
        array $data = []
    ) {
        parent::__construct(
            $name,
            $primaryFieldName,
            $requestFieldName,
            $reporting,
            $searchCriteriaBuilder,
            $request,
            $filterBuilder,
            $meta,
            $data
        );
    }

    /**
     * @inheritDoc
     */
    public function getSearchResult()
    {
        if (!$this->authorization->isAllowed('MageOS_Workflows::view')) {
            throw new AuthorizationException(__('You need permission to view workflows.'));
        }
        return parent::getSearchResult();
    }

    /**
     * @inheritDoc
     */
    public function addFilter(Filter $filter)
    {
        if ($filter->getConditionType() === 'fulltext') {
            $filter->setConditionType('like');
            $filter->setValue('%' . addcslashes(trim((string) $filter->getValue()), '%_\\') . '%');
        }
        parent::addFilter($filter);
    }
}
