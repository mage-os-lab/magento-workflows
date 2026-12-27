<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use MageOS\Workflows\Model\Search\SearchException;

/** Resolve relative dates against the selected website's clock, once per report. */
class QueryPeriod
{
    /** @return array<string, string> */
    public static function read(QueryWords $words, \DateTimeImmutable $today): array
    {
        if ($words->take('during')) {
            $config = ['period' => $words->next()];
            if ($config['period'] === 'custom' || Period::problems($config)) {
                throw new SearchException((string) __('Use a preset such as DURING last_month or DURING last_7_days.'));
            }
            return $config;
        }
        if (!$words->take('since')) {
            throw new SearchException((string) __('Choose a period with SINCE today or DURING last_month.'));
        }
        $config = [
            'period' => 'custom',
            'from' => self::date($words->next(), $today),
            'to' => $words->take('until') ? self::date($words->next(), $today) : $today->format('Y-m-d'),
        ];
        $errors = Period::problems($config, false);
        if ($errors !== []) {
            throw new SearchException(reset($errors));
        }
        return $config;
    }

    private static function date(string $word, \DateTimeImmutable $today): string
    {
        if (preg_match("/^'(\\d{4}-\\d\\d-\\d\\d)'$/D", $word, $match)) {
            return $match[1];
        }
        if (preg_match('/^\d{4}-\d\d-\d\d$/D', $word)) {
            return $word;
        }
        if (in_array($word, ['today', 'yesterday'], true)) {
            return ($word === 'today' ? $today : $today->modify('-1 day'))->format('Y-m-d');
        }
        if (preg_match('/^-(\d{1,3})([dwmy])$/D', $word, $match)) {
            $n = (int) $match[1];
            if (in_array($match[2], ['d', 'w'], true)) {
                $days = $match[2] === 'w' ? 7 * $n : $n;
                return $today->modify("-$days days")->format('Y-m-d');
            }
            if ($match[2] === 'y') {
                $n *= 12;
            }
            // Clamp the 29th to 31st to the last day of the target month.
            $first = $today->modify('first day of this month')->modify("-$n months");
            return $first->format('Y-m-') . sprintf('%02d', min((int) $today->format('d'), (int) $first->format('t')));
        }
        throw new SearchException((string) __('Use today, yesterday, a relative date like -7d or a date like 2026-03-01.'));
    }
}
