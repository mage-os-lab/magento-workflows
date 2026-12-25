<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Math;

/**
 * Exact arithmetic for money: 0.1 + 0.2 is 0.3. Numbers go in and come out as
 * text without trailing zeros, with up to ten decimals.
 */
class Decimal
{
    private const SCALE = 10;

    public function isNumber(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value);
    }

    public function add(string $a, string $b): string
    {
        return $this->clean(bcadd($this->plain($a), $this->plain($b), self::SCALE));
    }

    public function subtract(string $a, string $b): string
    {
        return $this->clean(bcsub($this->plain($a), $this->plain($b), self::SCALE));
    }

    public function multiply(string $a, string $b): string
    {
        return $this->clean(bcmul($this->plain($a), $this->plain($b), self::SCALE));
    }

    /**
     * @throws \InvalidArgumentException when dividing by zero
     */
    public function divide(string $a, string $b): string
    {
        $this->assertNotZero($b);
        return $this->clean(bcdiv($this->plain($a), $this->plain($b), self::SCALE));
    }

    /**
     * What is left after dividing
     *
     * @throws \InvalidArgumentException when dividing by zero
     */
    public function modulo(string $a, string $b): string
    {
        $this->assertNotZero($b);
        return $this->clean(bcmod($this->plain($a), $this->plain($b), self::SCALE));
    }

    /**
     * @return int -1, 0 or 1
     */
    public function compare(string $a, string $b): int
    {
        return bccomp($this->plain($a), $this->plain($b), self::SCALE);
    }

    /**
     * 2.345 becomes 2.35, -2.345 becomes -2.35
     */
    public function round(string $value, int $decimals = 0): string
    {
        $decimals = max(0, min(self::SCALE, $decimals));
        $half = ($this->isNegative($value) ? '-' : '') . '0.' . str_repeat('0', $decimals) . '5';
        return $this->clean(bcadd($this->plain($value), $half, $decimals));
    }

    /**
     * With a fixed number of decimals: 12.5 becomes 12.50
     */
    public function format(string $value, int $decimals): string
    {
        $decimals = max(0, min(self::SCALE, $decimals));
        return bcadd($this->round($value, $decimals), '0', $decimals);
    }

    public function floor(string $value): string
    {
        $cut = bcadd($this->plain($value), '0', 0);
        return $this->clean($this->compare($value, $cut) < 0 ? bcsub($cut, '1', 0) : $cut);
    }

    public function ceil(string $value): string
    {
        $cut = bcadd($this->plain($value), '0', 0);
        return $this->clean($this->compare($value, $cut) > 0 ? bcadd($cut, '1', 0) : $cut);
    }

    public function abs(string $value): string
    {
        return $this->isNegative($value) ? $this->subtract('0', $value) : $this->clean($this->plain($value));
    }

    private function isNegative(string $value): bool
    {
        return $this->compare($value, '0') < 0;
    }

    private function assertNotZero(string $value): void
    {
        if ($this->compare($value, '0') === 0) {
            throw new \InvalidArgumentException((string) __('Dividing by zero is not possible.'));
        }
    }

    /**
     * bcmath reads digits only, no "1.0E-5" and no ".5"
     */
    private function plain(string $value): string
    {
        $value = trim($value);
        return preg_match('/^-?\d+(\.\d+)?$/', $value) ? $value : sprintf('%.' . self::SCALE . 'F', (float) $value);
    }

    private function clean(string $value): string
    {
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
        return $value === '-0' || $value === '' ? '0' : $value;
    }
}
