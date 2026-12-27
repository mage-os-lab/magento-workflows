<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

/**
 * Which digest an event belongs to, and when that one is due.
 *
 * - With a schedule: the last time the schedule matched. All events up to the next time get the same
 *   key, and a unique index sees to it that there is one digest.
 * - With a time span: the time of the first event. The others join the digest that is open.
 *
 * flush_due_at is in UTC.
 */
class WindowKeyCalculator
{
    private const MAX_RECENT_WINDOWS = 32;

    /** @var array<string, array{window_key: string, flush_due_at: string}> */
    private array $recentWindows = [];

    public function __construct(
        private readonly CronSchedule $cronSchedule
    ) {
    }

    /**
     * @return array{window_key: string, flush_due_at: string}
     * @throws \InvalidArgumentException on an unusable window policy
     */
    public function resolve(AggregationConfig $config, int $nowTs): array
    {
        return match ($config->getWindowType()) {
            AggregationConfig::WINDOW_SCHEDULE => $this->resolveSchedule($config, $nowTs),
            AggregationConfig::WINDOW_INTERVAL => $this->resolveInterval($config, $nowTs),
            default => throw new \InvalidArgumentException(
                'Aggregation window policy must be "schedule" or "interval"'
            ),
        };
    }

    /**
     * @return array{window_key: string, flush_due_at: string}
     */
    private function resolveSchedule(AggregationConfig $config, int $nowTs): array
    {
        $cron = $config->getCron();
        if ($cron === null) {
            throw new \InvalidArgumentException('Schedule window policy requires a cron expression');
        }
        $timezone = $config->getTimezone();
        $tz = new \DateTimeZone($timezone);

        // CronSchedule starts both searches at the minute boundary. Use the absolute
        // minute so the two occurrences of a local hour at the end of DST stay distinct.
        $key = intdiv($nowTs, 60) . "\0" . $timezone . "\0" . $cron;
        if (isset($this->recentWindows[$key])) {
            return $this->recentWindows[$key];
        }

        $windowStart = $this->cronSchedule->previous($nowTs, $cron, $tz);
        $flushDue = $this->cronSchedule->next($nowTs, $cron, $tz);

        $window = [
            'window_key' => (new \DateTimeImmutable('@' . $windowStart))->setTimezone($tz)->format('c'),
            'flush_due_at' => gmdate('Y-m-d H:i:s', $flushDue),
        ];
        // Bound memory in a long-lived consumer. Only dates are shared, never batch state.
        if (count($this->recentWindows) >= self::MAX_RECENT_WINDOWS) {
            array_shift($this->recentWindows);
        }
        $this->recentWindows[$key] = $window;
        return $window;
    }

    /**
     * @return array{window_key: string, flush_due_at: string}
     */
    private function resolveInterval(AggregationConfig $config, int $nowTs): array
    {
        $duration = $config->getDuration();
        if ($duration === null) {
            throw new \InvalidArgumentException('Interval window policy requires a duration');
        }
        try {
            $interval = new \DateInterval($duration);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(
                sprintf('Interval window duration "%s" is not a valid ISO-8601 duration', $duration),
                0,
                $e
            );
        }
        $flushDue = (new \DateTimeImmutable('@' . $nowTs))->add($interval)->getTimestamp();

        return [
            'window_key' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
            'flush_due_at' => gmdate('Y-m-d H:i:s', $flushDue),
        ];
    }
}
