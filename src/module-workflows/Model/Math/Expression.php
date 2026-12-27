<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Math;

use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Text\ShopFormat;

/**
 * Calculates texts such as "(39.00 - 5) * 10%" or "if(3 > 2, 'yes', 'no')".
 * It knows numbers, quoted texts, + - * / %, comparisons, and/or and the
 * functions below, and nothing else. There is no way from here to PHP code.
 *
 * The text is read into closures first and calculated after, so if() only
 * looks at the side it needs: if(q = 0, 0, total / q) works.
 */
class Expression
{
    /** Function => fewest and most arguments */
    public const FUNCTIONS = [
        'round' => [1, 2],
        'floor' => [1, 1],
        'ceil' => [1, 1],
        'abs' => [1, 1],
        'min' => [1, 50],
        'max' => [1, 50],
        'mod' => [2, 2],
        'if' => [3, 3],
        'days_between' => [2, 2],
        'add_days' => [2, 2],
        'today' => [0, 0],
        'now' => [0, 0],
    ];

    private const MAX_LENGTH = 5000;
    private const MAX_DEPTH = 40;
    private const TOKEN = '/\s*(?:(?<number>\d+(?:\.\d+)?)|(?<text>"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')'
        . '|(?<name>[a-z_]+)|(?<sign>==|!=|<>|>=|<=|[-+*\/%()=<>,]))/Ai';

    /** @var array<int, array{0: string, 1: string}> */
    private array $tokens = [];
    private int $position = 0;
    private int $depth = 0;

    /** Whether the value that was just read ends with % */
    private bool $isPercentage = false;

    private ShopFormat $shopFormat;

    public function __construct(
        private readonly Decimal $decimal
    ) {
        $this->shopFormat = new ShopFormat();
    }

    /**
     * Every placeholder becomes a number or a quoted text, so it needs no
     * quotes of its own: "{{ trigger.status }}" = "pending" is fine, too.
     */
    public static function unquotePlaceholders(string $expression): string
    {
        return (string) preg_replace('/(["\'])(\{\{(?:(?!\}\}).)*+\}\})\1/s', '$2', $expression);
    }

    /**
     * @throws \InvalidArgumentException with a message for the merchant
     */
    public function calculate(string $expression, ShopFormat $shopFormat = new ShopFormat()): string
    {
        $this->shopFormat = $shopFormat;
        $value = $this->parse($expression)();
        return is_bool($value) ? ($value ? '1' : '0') : $value;
    }

    /**
     * Read the calculation without doing it
     *
     * @return \Closure(): (string|bool)
     * @throws \InvalidArgumentException with a message for the merchant
     */
    public function parse(string $expression): \Closure
    {
        $this->tokens = $this->tokenize($expression);
        $this->position = $this->depth = 0;
        if ($this->tokens === []) {
            throw new \InvalidArgumentException((string) __('There is nothing to calculate.'));
        }
        $result = $this->parseOr();
        if ($this->position < count($this->tokens)) {
            throw $this->unexpected();
        }
        return $result;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function tokenize(string $expression): array
    {
        if (strlen($expression) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException((string) __('The calculation is too long.'));
        }
        $tokens = [];
        $offset = 0;
        $expression = rtrim($expression);
        while ($offset < strlen($expression)) {
            if (!preg_match(self::TOKEN, $expression, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
                throw new \InvalidArgumentException((string) __(
                    'The calculation can\'t be read from here: %1',
                    mb_substr(trim(substr($expression, $offset)), 0, 30)
                ));
            }
            $offset += strlen((string) $match[0]);
            $tokens[] = match (true) {
                $match['number'] !== null => ['number', $match['number']],
                $match['text'] !== null => ['text', stripslashes(substr($match['text'], 1, -1))],
                $match['name'] !== null => ['name', strtolower($match['name'])],
                default => ['sign', (string) $match['sign']],
            };
        }
        return $tokens;
    }

    private function parseOr(): \Closure
    {
        $left = $this->parseAnd();
        while ($this->accept('name', 'or')) {
            $right = $this->parseAnd();
            $left = fn (): bool => $this->isTrue($left()) || $this->isTrue($right());
        }
        return $left;
    }

    private function parseAnd(): \Closure
    {
        $left = $this->parseComparison();
        while ($this->accept('name', 'and')) {
            $right = $this->parseComparison();
            $left = fn (): bool => $this->isTrue($left()) && $this->isTrue($right());
        }
        return $left;
    }

    private function parseComparison(): \Closure
    {
        $left = $this->parseSum();
        $operator = $this->accept('sign', '=', '==', '!=', '<>', '>', '>=', '<', '<=');
        if ($operator === null) {
            return $left;
        }
        $right = $this->parseSum();
        $operator = ['=' => '==', '<>' => '!='][$operator] ?? $operator;
        return fn (): bool => (new ValueComparator($this->shopFormat))
            ->matches($this->text($left()), $operator, $this->text($right()));
    }

    private function parseSum(): \Closure
    {
        $left = $this->parseProduct();
        while (($sign = $this->accept('sign', '+', '-')) !== null) {
            $right = $this->parseProduct();
            if ($this->isPercentage) {
                // "100 - 10%" is 90, as on any calculator
                $percent = $right;
                $whole = $left;
                $right = fn (): string => $this->decimal->multiply(
                    $this->number($whole()),
                    $this->number($percent())
                );
            }
            $left = $sign === '+'
                ? fn (): string => $this->decimal->add($this->number($left()), $this->number($right()))
                : fn (): string => $this->decimal->subtract($this->number($left()), $this->number($right()));
        }
        return $left;
    }

    private function parseProduct(): \Closure
    {
        $left = $this->parseValue();
        while (($sign = $this->accept('sign', '*', '/')) !== null) {
            $right = $this->parseValue();
            $left = $sign === '*'
                ? fn (): string => $this->decimal->multiply($this->number($left()), $this->number($right()))
                : fn (): string => $this->decimal->divide($this->number($left()), $this->number($right()));
            $this->isPercentage = false;
        }
        return $left;
    }

    /**
     * A number, a text, a function or something in brackets, with "-" before or "%" after it
     */
    private function parseValue(): \Closure
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException((string) __('The calculation has too many brackets.'));
        }
        if ($this->accept('sign', '-') !== null) {
            $value = $this->parseValue();
            $this->depth--;
            return fn (): string => $this->decimal->subtract('0', $this->number($value()));
        }
        [$kind, $token] = $this->tokens[$this->position++] ?? ['', ''];
        if ($kind === 'number' || $kind === 'text') {
            $value = static fn (): string => $token;
        } elseif ($kind === 'name' && isset(self::FUNCTIONS[$token])) {
            $value = $this->parseFunction($token);
        } elseif ($kind === 'sign' && $token === '(') {
            $value = $this->parseOr();
            $this->expect(')');
        } else {
            $this->position--;
            throw $this->unexpected();
        }
        $this->isPercentage = $this->accept('sign', '%') !== null;
        if ($this->isPercentage) {
            $whole = $value;
            $value = fn (): string => $this->decimal->divide($this->number($whole()), '100');
        }
        $this->depth--;
        return $value;
    }

    private function parseFunction(string $name): \Closure
    {
        $this->expect('(');
        $arguments = [];
        if ($this->accept('sign', ')') === null) {
            do {
                $arguments[] = $this->parseOr();
            } while ($this->accept('sign', ',') !== null);
            $this->expect(')');
        }
        [$fewest, $most] = self::FUNCTIONS[$name];
        if (count($arguments) < $fewest || count($arguments) > $most) {
            throw new \InvalidArgumentException((string) __('%1() needs a different number of values.', $name));
        }
        return fn (): string|bool => $this->callFunction($name, $arguments);
    }

    /**
     * @param \Closure[] $arguments
     */
    private function callFunction(string $name, array $arguments): string|bool
    {
        if ($name === 'if') {
            return $this->isTrue($arguments[0]()) ? $arguments[1]() : $arguments[2]();
        }
        $values = array_map(static fn (\Closure $argument): string|bool => $argument(), $arguments);
        switch ($name) {
            case 'today':
                return $this->shopFormat->getToday();
            case 'now':
                return gmdate('Y-m-d H:i:s');
            case 'days_between':
                return (string) (int) $this->date($values[0])->diff($this->date($values[1]))->format('%r%a');
            case 'add_days':
                $days = $this->number($values[1]);
                $date = $this->date($values[0])->modify(sprintf('%+d days', (int) $days));
                return strlen(trim($this->text($values[0]))) > 10
                    ? $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
                    : $date->format('Y-m-d');
        }

        $numbers = array_map([$this, 'number'], $values);
        return match ($name) {
            'round' => $this->decimal->round($numbers[0], (int) ($numbers[1] ?? 0)),
            'floor' => $this->decimal->floor($numbers[0]),
            'ceil' => $this->decimal->ceil($numbers[0]),
            'abs' => $this->decimal->abs($numbers[0]),
            'mod' => $this->decimal->modulo($numbers[0], $numbers[1]),
            'min' => array_reduce(
                $numbers,
                fn (?string $a, string $b): string => $a !== null && $this->decimal->compare($a, $b) < 0 ? $a : $b
            ),
            default => array_reduce(
                $numbers,
                fn (?string $a, string $b): string => $a !== null && $this->decimal->compare($a, $b) > 0 ? $a : $b
            ),
        };
    }

    private function number(string|bool $value): string
    {
        $value = $this->text($value);
        if (trim($value) === '') {
            throw new \InvalidArgumentException((string) __(
                'A value in the calculation is empty. Give it a fallback, for example {{ trigger.total_paid | default: 0 }}.'
            ));
        }
        if (!$this->decimal->isNumber($value)) {
            throw new \InvalidArgumentException((string) __('"%1" is not a number.', mb_substr($value, 0, 60)));
        }
        return $value;
    }

    private function text(string|bool $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : $value;
    }

    private function isTrue(string|bool $value): bool
    {
        return is_bool($value)
            ? $value
            : trim($value) !== '' && !($this->decimal->isNumber($value) && $this->decimal->compare($value, '0') === 0);
    }

    private function date(string|bool $value): \DateTimeImmutable
    {
        $value = trim($this->text($value));
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
                return $this->shopFormat->parseDate($value);
            }
        } catch (\Exception) {
            // Same answer as for anything else that isn't a date
        }
        throw new \InvalidArgumentException((string) __('"%1" is not a date.', mb_substr($value, 0, 60)));
    }

    private function accept(string $kind, string ...$tokens): ?string
    {
        $next = $this->tokens[$this->position] ?? null;
        if ($next === null || $next[0] !== $kind || !in_array($next[1], $tokens, true)) {
            return null;
        }
        $this->position++;
        return $next[1];
    }

    private function expect(string $sign): void
    {
        if ($this->accept('sign', $sign) === null) {
            throw $this->unexpected();
        }
    }

    private function unexpected(): \InvalidArgumentException
    {
        $token = $this->tokens[$this->position][1] ?? null;
        return new \InvalidArgumentException((string) ($token === null
            ? __('The calculation is incomplete. Something is missing at the end.')
            : __('The calculation can\'t be read at "%1".', mb_substr($token, 0, 30))));
    }
}
