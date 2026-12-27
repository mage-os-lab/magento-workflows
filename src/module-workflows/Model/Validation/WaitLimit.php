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
    private const PATH_DAYS = 'mageos_workflows/guards/max_path_delay_days';
    private const DEFAULT_PATH_DAYS = 91;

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

    public function getPathDays(): int
    {
        $days = (int) $this->scopeConfig->getValue(self::PATH_DAYS);
        return $days > 0 ? $days : self::DEFAULT_PATH_DAYS;
    }

    /**
     * @param string $duration ISO 8601
     */
    public function isTooLong(string $duration, bool $isBusinessDays = false): bool
    {
        return $this->seconds($duration, $isBusinessDays) > $this->getDays() * 86400;
    }

    /**
     * Compare declared durations from the same Monday in a non-leap year.
     * A local time of day affects the wake-up, not the length entered by the merchant.
     */
    public function seconds(string $duration, bool $isBusinessDays = false): int
    {
        $start = new \DateTimeImmutable('2001-01-01', new \DateTimeZone('UTC'));
        try {
            [$end] = $this->delayCalculator->computeResumeAt(
                $start,
                ['duration' => $duration, 'business_days' => $isBusinessDays],
                'UTC',
                0
            );
            return max(0, $end->getTimestamp() - $start->getTimestamp());
        } catch (\InvalidArgumentException) {
            return 0; // the structural check names it
        }
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        return ['limits' => ['waitDays' => $this->getDays(), 'pathWaitDays' => $this->getPathDays()]];
    }
}
