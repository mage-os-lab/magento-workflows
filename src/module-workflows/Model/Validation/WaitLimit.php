<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Engine\Executor;

/**
 * How long a step may wait at most, as set in the configuration.
 */
class WaitLimit implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DelayCalculator $delayCalculator
    ) {
    }

    public function getDays(): int
    {
        $days = (int) $this->scopeConfig->getValue(Executor::CONFIG_MAX_DELAY_DAYS);

        return $days > 0 ? $days : Executor::DEFAULT_MAX_DELAY_DAYS;
    }

    /**
     * @param string $duration ISO 8601
     */
    public function isTooLong(string $duration, bool $isBusinessDays = false): bool
    {
        // A year without a leap day, so that "1 year" fits into 365 days
        $start = new \DateTimeImmutable('2001-01-01', new \DateTimeZone('UTC'));
        try {
            return $this->delayCalculator->computeResumeAt(
                $start,
                ['duration' => $duration, 'business_days' => $isBusinessDays],
                'UTC',
                $this->getDays()
            )[1];
        } catch (\InvalidArgumentException) {
            return false; // the structural check names it
        }
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        return ['limits' => ['waitDays' => $this->getDays()]];
    }
}
