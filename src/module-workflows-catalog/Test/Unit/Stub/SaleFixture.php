<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\WorkflowsCatalog\Model\Product\CustomerPrice;
use MageOS\WorkflowsCatalog\Model\Product\SaleStarts;

/**
 * Prices on December 24, 2026
 */
class SaleFixture
{
    public const TODAY = '2026-12-24';

    public static function customerPrice(): CustomerPrice
    {
        return new CustomerPrice(new class implements TimezoneInterface {
            public function isScopeDateInInterval($scope, $dateFrom = null, $dateTo = null)
            {
                return substr((string) ($dateFrom ?? ''), 0, 10) <= SaleFixture::TODAY
                    && substr((string) ($dateTo ?? '9999'), 0, 10) >= SaleFixture::TODAY;
            }

            public function getDefaultTimezonePath()
            {
            }

            public function getDefaultTimezone()
            {
            }

            public function getConfigTimezone($scopeType = null, $scopeCode = null): string
            {
                return 'UTC';
            }

            public function getDateFormat($type = \IntlDateFormatter::SHORT)
            {
            }

            public function getDateFormatWithLongYear()
            {
            }

            public function getTimeFormat($type = null)
            {
            }

            public function getDateTimeFormat($type)
            {
            }

            public function date($date = null, $locale = null, $useTimezone = true, $includeTime = true)
            {
            }

            public function scopeDate($scope = null, $date = null, $includeTime = false)
            {
            }

            public function scopeTimeStamp($scope = null)
            {
            }

            public function formatDate($date = null, $format = \IntlDateFormatter::SHORT, $showTime = false)
            {
            }

            public function formatDateTime(
                $date,
                $dateType = \IntlDateFormatter::SHORT,
                $timeType = \IntlDateFormatter::SHORT,
                $locale = null,
                $timezone = null,
                $pattern = null
            ) {
            }

            public function convertConfigTimeToUtc($date, $format = 'Y-m-d H:i:s')
            {
            }
        });
    }

    /**
     * @return SaleStarts&object{started: int[]}
     */
    public static function saleStarts(): SaleStarts
    {
        return new class extends SaleStarts {
            /** @var int[] */
            public array $started = [];

            public function __construct()
            {
            }

            public function publish(array $productIds, int $storeId): void
            {
                array_push($this->started, ...$productIds);
            }
        };
    }
}
