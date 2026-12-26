<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

/**
 * When to ask again about an open approval
 */
class ReminderTime
{
    /**
     * @param string|null $every ISO 8601 duration, null for never
     * @param string $dueAt UTC, nobody has to decide after that
     * @return string|null UTC, null when the time is up before that
     */
    public static function getNext(?string $every, string $dueAt): ?string
    {
        if ((string) $every === '') {
            return null;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $next = $now->add(new \DateInterval($every));

        return $next > $now && $next < new \DateTimeImmutable($dueAt, new \DateTimeZone('UTC'))
            ? $next->format('Y-m-d H:i:s')
            : null;
    }
}
