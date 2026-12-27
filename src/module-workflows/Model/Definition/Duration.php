<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

/**
 * "P2DT3H" in words: "2 days 3 hours"
 */
class Duration
{
    public static function toText(string $iso8601): string
    {
        if ($iso8601 === '') {
            return (string) __('a while');
        }
        try {
            $interval = new \DateInterval($iso8601);
        } catch (\Exception $e) {
            return $iso8601;
        }

        $parts = array_map('strval', array_filter([
            $interval->y ? ($interval->y === 1 ? __('1 year') : __('%1 years', $interval->y)) : null,
            $interval->m ? ($interval->m === 1 ? __('1 month') : __('%1 months', $interval->m)) : null,
            $interval->d ? ($interval->d === 1 ? __('1 day') : __('%1 days', $interval->d)) : null,
            $interval->h ? ($interval->h === 1 ? __('1 hour') : __('%1 hours', $interval->h)) : null,
            $interval->i ? ($interval->i === 1 ? __('1 minute') : __('%1 minutes', $interval->i)) : null,
            $interval->s ? ($interval->s === 1 ? __('1 second') : __('%1 seconds', $interval->s)) : null,
        ]));

        return $parts !== [] ? implode(' ', $parts) : (string) __('a moment');
    }
}
