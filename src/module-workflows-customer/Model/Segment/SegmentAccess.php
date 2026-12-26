<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Lookup\RecordAccess;

class SegmentAccess
{
    public const CUSTOMERS = 'Magento_Customer::manage';
    public const ORDERS = 'Magento_Sales::actions_view';

    public function __construct(
        private readonly RecordAccess $access,
        private readonly SegmentCatalog $catalog
    ) {
    }

    public function canRead(): bool
    {
        return $this->access->hasPermission(self::CUSTOMERS) && $this->access->hasPermission(self::ORDERS);
    }

    /**
     * Check both at activation and during a run. A website can disappear or change currency in between.
     *
     * @param int[] $websites
     */
    public function resolve(mixed $code, array $websites): Segment
    {
        if (!$this->canRead()) {
            throw new LocalizedException(__('You need access to customers and orders to check membership.'));
        }
        $segment = $this->catalog->get(is_string($code) ? $code : '');
        if ($websites !== [] && !in_array($segment->websiteId, $websites, true)) {
            throw new LocalizedException(__('Choose a segment on one of the workflow websites.'));
        }
        $this->catalog->websiteFor($segment);
        return $segment;
    }
}
