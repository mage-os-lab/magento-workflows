<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * Periods the run list can show
 */
class RunPeriod implements OptionSourceInterface
{
    public const TODAY = 'today';
    /** The same seven days as in RunStatistics, so that the number and the list match */
    public const WEEK = 'week';

    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @inheritDoc
     *
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::TODAY, 'label' => __('Today')],
            ['value' => self::WEEK, 'label' => __('Last 7 days')],
        ];
    }

    /**
     * @return string|null UTC, null for an unknown period
     */
    public function getStart(string $period): ?string
    {
        return match ($period) {
            self::TODAY => (new \DateTime('today', new \DateTimeZone($this->timezone->getConfigTimezone())))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s'),
            self::WEEK => gmdate('Y-m-d H:i:s', time() - 7 * 86400),
            default => null,
        };
    }
}
