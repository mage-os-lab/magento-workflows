<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Attribute;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads the dates merchants enter: 2026-12-24, 2026-12-24 10:30:00, today or +30 days.
 */
class DateParser
{
    private const PATTERN = '/^(\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?|now|today|tomorrow'
        . '|[+-]\d{1,4} (day|week|month|year)s?)$/i';

    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @throws LocalizedException
     */
    public function parse(string $value, int $storeId, string $format = 'Y-m-d'): string
    {
        if (preg_match(self::PATTERN, $value)) {
            try {
                $date = new \DateTimeImmutable($value, new \DateTimeZone(
                    (string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string)$storeId) ?: 'UTC'
                ));
                // PHP turns 2026-02-31 into 3 March
                if (!ctype_digit($value[0]) || str_starts_with($value, $date->format('Y-m-d'))) {
                    return $date->format($format);
                }
            } catch (\Exception $e) {
                unset($e);
            }
        }
        throw new LocalizedException(__('"%1" is not a date. Use a date like 2026-12-24, or +30 days.', $value));
    }
}
