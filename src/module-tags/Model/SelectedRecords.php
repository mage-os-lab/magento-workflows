<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Ui\Component\MassAction\Filter;

/**
 * The entries somebody selected in a list, including "all that match the filters"
 */
class SelectedRecords
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Filter $filter,
        private readonly OrderCollectionFactory $orderCollectionFactory,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly ProductCollectionFactory $productCollectionFactory
    ) {
    }

    /**
     * @return int[] not empty
     * @throws LocalizedException when nothing is selected
     */
    public function getIds(RecordType $type): array
    {
        $collection = $this->filter->getCollection(match ($type) {
            RecordType::Order => $this->orderCollectionFactory->create(),
            RecordType::Customer => $this->customerCollectionFactory->create(),
            RecordType::Product => $this->productCollectionFactory->create(),
        });
        return $this->check($collection->getAllIds());
    }

    /**
     * The same for the list of all tags
     *
     * @return int[] not empty
     * @throws LocalizedException when nothing is selected
     */
    public function getTagIds(): array
    {
        $isAnySelected = $this->request->getParam(Filter::SELECTED_PARAM)
            || $this->request->getParam(Filter::EXCLUDED_PARAM);
        if (!$isAnySelected) {
            throw new LocalizedException(__('Select at least one tag.'));
        }
        $listing = $this->filter->getComponent();
        $this->filter->prepareComponent($listing);
        $this->filter->applySelectionOnTargetProvider();
        $dataProvider = $listing->getContext()->getDataProvider();
        $dataProvider->setLimit(0, 0);
        $ids = [];
        foreach ($dataProvider->getSearchResult()->getItems() as $tag) {
            $ids[] = $tag->getId();
        }
        return $this->check($ids);
    }

    /**
     * @param array<int|string> $ids
     * @return int[]
     * @throws LocalizedException
     */
    private function check(array $ids): array
    {
        return $ids !== []
            ? array_map('intval', $ids)
            : throw new LocalizedException(__('What you selected no longer exists. Reload the page.'));
    }
}
