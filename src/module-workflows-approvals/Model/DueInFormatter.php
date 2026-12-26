<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

/**
 * How much time is left for a decision, like "in 6 days"
 */
class DueInFormatter
{
    /**
     * @param string|null $dueAt UTC 'Y-m-d H:i:s'
     */
    public function format(?string $dueAt, ?\DateTimeImmutable $now = null): string
    {
        $due = $dueAt === null ? false : date_create_immutable($dueAt, new \DateTimeZone('UTC'));
        if (trim((string) $dueAt) === '' || $due === false) {
            return '';
        }
        $seconds = $due->getTimestamp() - ($now ?? new \DateTimeImmutable())->getTimestamp();
        $days = (int) round($seconds / 86400);
        $hours = (int) round($seconds / 3600);
        $minutes = (int) round($seconds / 60);

        return (string) match (true) {
            $seconds <= 0 => __('Time is up'),
            $minutes < 2 => __('in 1 minute'),
            $minutes < 60 => __('in %1 minutes', $minutes),
            $hours < 2 => __('in 1 hour'),
            $hours < 48 => __('in %1 hours', $hours),
            default => __('in %1 days', $days),
        };
    }
}
