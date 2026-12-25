<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

/**
 * How one store writes dates and prices. The database keeps times in UTC and
 * prices like 39.0000. Merchants and customers expect neither.
 */
class ShopFormat
{
    /** Short names for "date", written the way the store's language does: [date style, time style] */
    private const STYLES = [
        'short' => [\IntlDateFormatter::SHORT, \IntlDateFormatter::NONE],
        'medium' => [\IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE],
        'long' => [\IntlDateFormatter::LONG, \IntlDateFormatter::NONE],
        'full' => [\IntlDateFormatter::FULL, \IntlDateFormatter::NONE],
        'time' => [\IntlDateFormatter::NONE, \IntlDateFormatter::SHORT],
        'date and time' => [\IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT],
    ];

    /** Names of months and days in PHP formats, as ICU patterns */
    private const NAMES = ['F' => 'MMMM', 'M' => 'MMM', 'l' => 'EEEE', 'D' => 'EEE'];

    private readonly \DateTimeZone $zone;

    public function __construct(
        ?\DateTimeZone $zone = null,
        private readonly string $locale = 'en_US',
        private readonly string $currency = 'USD'
    ) {
        $this->zone = $zone ?? new \DateTimeZone('UTC');
    }

    /**
     * For browsers, which can write dates and prices the same way
     *
     * @return array{locale: string, timezone: string, currency: string}
     */
    public function toArray(): array
    {
        return [
            'locale' => str_replace('_', '-', $this->locale),
            'timezone' => $this->zone->getName(),
            'currency' => $this->currency,
        ];
    }

    /**
     * A time without a zone is UTC, like everything from the database. A day is a day of the shop.
     *
     * @throws \Exception when it isn't a date
     */
    public function parseDate(string $value): \DateTimeImmutable
    {
        // "2026-12-26 00:00:00" is how Magento stores a day, such as the end of a special price
        $hasTime = preg_match('/\d:\d\d/', $value) === 1 && !str_ends_with($value, ' 00:00:00');
        return (new \DateTimeImmutable($value, $hasTime ? new \DateTimeZone('UTC') : $this->zone))
            ->setTimezone($this->zone);
    }

    public function getToday(): string
    {
        return $this->parseDate('now')->format('Y-m-d');
    }

    /**
     * @param string $format one of STYLES or a PHP date format
     */
    public function formatDate(\DateTimeInterface $date, string $format): string
    {
        if (isset(self::STYLES[$format])) {
            return $this->intl($date, ...self::STYLES[$format]);
        }
        $text = '';
        for ($i = 0, $length = strlen($format); $i < $length; $i++) {
            $char = $format[$i];
            $text .= match (true) {
                $char === '\\' => $format[++$i] ?? '',
                isset(self::NAMES[$char]) => $this->intl($date, 0, 0, self::NAMES[$char]),
                default => $date->format($char),
            };
        }
        return $text;
    }

    /**
     * @param string|null $currency code, by default the base currency of the store
     */
    public function formatMoney(string $amount, ?string $currency): string
    {
        $currency = preg_match('/^[A-Z]{3}$/', (string) $currency) ? $currency : $this->currency;
        return (string) (new \NumberFormatter($this->locale, \NumberFormatter::CURRENCY))
            ->formatCurrency((float) $amount, (string) $currency);
    }

    /**
     * 3.5000 as 3.5, or 3,5 in a German shop
     */
    public function formatNumber(string $number): string
    {
        $formatter = new \NumberFormatter($this->locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 4);

        return (string) $formatter->format((float) $number);
    }

    /**
     * @param string $code "DE"; something else stays as it is
     */
    public function formatCountry(string $code): string
    {
        return preg_match('/^[A-Z]{2}$/', $code) === 1
            ? ((string) \Locale::getDisplayRegion('-' . $code, $this->locale) ?: $code)
            : $code;
    }

    private function intl(\DateTimeInterface $date, int $dateStyle, int $timeStyle, string $pattern = ''): string
    {
        $formatter = new \IntlDateFormatter(
            $this->locale,
            $dateStyle,
            $timeStyle,
            $this->zone,
            \IntlDateFormatter::GREGORIAN,
            $pattern
        );
        return (string) $formatter->format($date);
    }
}
