<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Suppression;


/**
 * Keeps workflows silent during an import or another mass change:
 *
 *   WorkflowSuppression::scope(function () use ($import) { $import->run(); });
 *
 * Events of that time carry a mark through the queue, see QueuedEventPlugin. While all workflows
 * are paused (PauseSwitch), none starts either.
 */
class WorkflowSuppression
{
    /** For env.php and the command line. In the admin it is PauseSwitch */
    public const CONFIG_SUPPRESS_ALL = 'mageos_workflows/general/suppress_all';

    /**
     * Nesting counter: suppress() increments, restore() decrements
     */
    private static int $suppressionDepth = 0;

    public function __construct(
        private readonly PauseSwitch $pauseSwitch
    ) {
    }

    /**
     * Run $fn with workflow dispatch suppressed for its duration; returns $fn's result.
     */
    public static function scope(callable $fn): mixed
    {
        self::suppress();
        try {
            return $fn();
        } finally {
            self::restore();
        }
    }

    /**
     * Raise the suppression flag. Pair every call with restore(); prefer scope().
     */
    public static function suppress(): void
    {
        self::$suppressionDepth++;
    }

    /**
     * Lower the suppression flag raised by the matching suppress() call.
     */
    public static function restore(): void
    {
        if (self::$suppressionDepth > 0) {
            self::$suppressionDepth--;
        }
    }

    /**
     * True while inside a suppression scope or while all workflows are paused
     *
     * @phpstan-impure someone can pause them at any time
     */
    public function isSuppressed(): bool
    {
        return self::$suppressionDepth > 0 || $this->pauseSwitch->isPaused();
    }
}
