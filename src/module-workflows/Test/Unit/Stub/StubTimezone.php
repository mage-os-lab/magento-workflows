<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * A shop in the given time zone
 */
class StubTimezone implements TimezoneInterface
{
    public function __construct(private readonly string $zone = 'UTC')
    {
    }

    public function getConfigTimezone($scopeType = null, $scopeCode = null): string
    {
        return $this->zone;
    }

    public function getDefaultTimezonePath()
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getDefaultTimezone()
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getDateFormat($type = \IntlDateFormatter::SHORT)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getDateFormatWithLongYear()
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getTimeFormat($type = null)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getDateTimeFormat($type)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function date($date = null, $locale = null, $useTimezone = true, $includeTime = true)
    {
        return new \DateTime($date ?? 'now', new \DateTimeZone($this->zone));
    }

    public function scopeDate($scope = null, $date = null, $includeTime = false)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function scopeTimeStamp($scope = null)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function formatDate($date = null, $format = \IntlDateFormatter::SHORT, $showTime = false)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function isScopeDateInInterval($scope, $dateFrom = null, $dateTo = null)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function formatDateTime(
        $date,
        $dateType = \IntlDateFormatter::SHORT,
        $timeType = \IntlDateFormatter::SHORT,
        $locale = null,
        $timezone = null,
        $pattern = null
    ) {
        return (clone $date)->setTimezone(new \DateTimeZone($timezone ?? 'UTC'))->format('Y-m-d H:i');
    }

    public function convertConfigTimeToUtc($date, $format = 'Y-m-d H:i:s')
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
