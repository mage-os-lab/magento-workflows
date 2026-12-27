<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Variable\ItemList;
use MageOS\Workflows\Model\Variable\ValueReader;

/**
 * The filters of a text: {{ trigger.customer_name | upcase }}. Names and
 * behavior follow Liquid; the older names (upper, lower, trim, number, pluck,
 * count, table) keep working.
 *
 * A filter that doesn't fit a value leaves it as it is, so a typo or an
 * unusual value never empties a text. Two differences to Liquid: dividing
 * doesn't cut off decimals, and "date" also takes PHP formats.
 */
class Filters
{
    /** Filters that work on a whole list */
    private const LIST_FILTERS = [
        'count', 'size', 'pluck', 'map', 'join', 'table', 'json', 'first', 'last', 'sort', 'reverse', 'where', 'uniq',
        'sum', 'lines', 'compact', 'concat', 'slice', 'sort_natural', 'find', 'find_index', 'has', 'reject',
    ];
    private const TEXT_FILTERS = [
        'upper', 'upcase', 'lower', 'downcase', 'trim', 'strip', 'capitalize', 'append', 'prepend', 'remove', 'replace',
        'truncate', 'escape', 'url_encode', 'strip_html', 'newline_to_br', 'split', 'default', 'date', 'number',
        'money', 'button', 'link', 'escape_once', 'lstrip', 'rstrip', 'strip_newlines', 'truncatewords', 'url_decode',
        'remove_first', 'remove_last', 'replace_first', 'replace_last',
        'sha256', 'sha1', 'md5', 'blake3', 'hmac_sha256', 'hmac_sha1',
        'base64_encode', 'base64_decode', 'base64_url_safe_encode', 'base64_url_safe_decode',
    ];
    /** These change how a text is written, not what it says */
    private const STYLE_FILTERS = [
        'lstrip', 'rstrip', 'strip_newlines', 'truncatewords', 'escape_once',
        'default', 'escape', 'upper', 'upcase', 'lower', 'downcase', 'capitalize', 'trim', 'strip', 'truncate',
    ];
    private const MATH_FILTERS = [
        'plus', 'minus', 'times', 'divided_by', 'modulo', 'round', 'floor', 'ceil', 'abs', 'at_least', 'at_most',
    ];
    private const DATE_UNITS = 'second|minute|hour|day|week|month|year';
    private const DATE_FILTERS = ['date_plus', 'date_minus', 'plus_days', 'minus_days'];

    /** Map supported strftime conversions to PHP date formats. */
    private const STRFTIME = [
        '%Y' => 'Y', '%y' => 'y', '%m' => 'm', '%-m' => 'n', '%d' => 'd', '%-d' => 'j', '%e' => 'j', '%B' => 'F',
        '%b' => 'M', '%A' => 'l', '%a' => 'D', '%H' => 'H', '%-H' => 'G', '%I' => 'h', '%-I' => 'g', '%l' => 'g',
        '%M' => 'i', '%S' => 's', '%p' => 'A', '%P' => 'a', '%F' => 'Y-m-d', '%T' => 'H:i:s', '%s' => 'U',
        '%Z' => 'T', '%z' => 'O', '%%' => '%',
    ];

    /** A replacement can make a text much longer than the one it is used in */
    private const MAX_LENGTH = 2000000;
    private const MAX_ITEMS = 10000;
    private const MAX_DECIMALS = 20;

    private const BUTTON = 'display:inline-block;padding:12px 24px;background:#1f2937;color:#ffffff;'
        . 'border-radius:4px;text-decoration:none';

    private readonly ShopFormat $shopFormat;
    private readonly Decimal $decimal;
    private readonly ValueComparator $comparator;
    private readonly ListLayout $listLayout;

    public function __construct(?ShopFormat $shopFormat = null)
    {
        $this->listLayout = new ListLayout();
        $this->shopFormat = $shopFormat ?? new ShopFormat();
        $this->decimal = new Decimal();
        $this->comparator = new ValueComparator($this->shopFormat);
    }

    public function exists(string $name): bool
    {
        return in_array(
            $name,
            [...self::LIST_FILTERS, ...self::TEXT_FILTERS, ...self::MATH_FILTERS, ...self::DATE_FILTERS],
            true
        );
    }

    public function takesList(string $name): bool
    {
        return in_array($name, self::LIST_FILTERS, true);
    }

    /**
     * Whether people should read the value as they know it before this filter: "Germany" in capital letters is
     * "GERMANY". Calculating, comparing and formats of their own need the plain value.
     */
    public function takesReadable(string $name): bool
    {
        return in_array($name, self::STYLE_FILTERS, true);
    }

    /**
     * Whether the filter returned HTML that must not be escaped again
     */
    public function writesHtml(string $name, mixed $value, bool $useHtml): bool
    {
        return (!is_array($value) && in_array($name, ['escape', 'escape_once'], true)) || ($useHtml && match ($name) {
            'table' => is_array($value),
            'button', 'link' => is_scalar($value) && $this->isAddress((string) $value),
            default => false,
        });
    }

    /**
     * @param array<int, mixed> $arguments
     * @param bool $useHtml whether a table and a button are HTML, or lines
     * @param ValueReader|null $reader for a text that people read
     */
    public function apply(
        string $name,
        mixed $value,
        array $arguments,
        bool $useHtml = false,
        ?ValueReader $reader = null
    ): mixed {
        if ($name === 'concat') {
            $other = ItemList::from($arguments[0] ?? null);
            if (!is_array($value) || !array_is_list($value) || $other === null) {
                return $value;
            }
            $this->checkSize(count($value) + count($other));
            return array_merge($value, $other);
        }
        $text = isset($arguments[0]) ? $this->toText($arguments[0]) : null;
        if ($name === 'json') {
            return (string) json_encode(is_array($value) ? $value : $this->toText($value), JSON_UNESCAPED_SLASHES);
        }
        if (is_array($value) && in_array($name, ['table', 'lines'], true)) {
            if (array_filter(array_keys($value), 'is_string') !== []) {
                return $this->listLayout->renderRecord($value, $text, $reader, $useHtml && $name === 'table');
            }
            $list = array_values($value);
            return match (true) {
                $name === 'lines' => $this->listLayout->renderLines($list, $text, $reader),
                $useHtml => $this->listLayout->renderTable($list, $text, $reader),
                default => $this->listLayout->renderTextTable($list, $text, $reader),
            };
        }
        if (is_array($value)) {
            return $this->takesList($name) ? $this->applyToList($name, $value, $text, $arguments) : $value;
        }
        if ($name === 'size') {
            return (string) mb_strlen($this->toText($value));
        }
        $value = $this->toText($value);
        if ($name === 'button' || $name === 'link') {
            return $this->renderLink($value, (string) $text, $useHtml, $name === 'button');
        }
        return match (true) {
            in_array($name, self::MATH_FILTERS, true) => $this->calculate($name, $value, $text),
            in_array($name, self::DATE_FILTERS, true) => $this->moveDate($name, $value, $text),
            default => $this->applyToText($name, $value, $text, $arguments),
        };
    }

    /**
     * How a value looks in a text
     */
    public function toText(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode(array_values($value), JSON_UNESCAPED_SLASHES);
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        return (string) $value;
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function applyToText(string $name, string $value, ?string $argument, array $arguments): mixed
    {
        switch ($name) {
            case 'upper':
            case 'upcase':
                return mb_strtoupper($value);
            case 'lower':
            case 'downcase':
                return mb_strtolower($value);
            case 'trim':
            case 'strip':
                return trim($value);
            case 'lstrip':
                return ltrim($value);
            case 'rstrip':
                return rtrim($value);
            case 'strip_newlines':
                return str_replace(["\r", "\n"], '', $value);
            case 'capitalize':
                return mb_strtoupper(mb_substr($value, 0, 1)) . mb_strtolower(mb_substr($value, 1));
            case 'append':
                return $value . $argument;
            case 'prepend':
                return $argument . $value;
            case 'remove_first':
            case 'remove_last':
            case 'replace_first':
            case 'replace_last':
                if ($argument === null || $argument === '') {
                    return $value;
                }
                $at = str_ends_with($name, '_last') ? strrpos($value, $argument) : strpos($value, $argument);
                $text = str_starts_with($name, 'replace_') ? $this->toText($arguments[1] ?? '') : '';
                return $at === false ? $value : substr_replace($value, $text, $at, strlen($argument));
            case 'remove':
                return $argument === null || $argument === '' ? $value : str_replace($argument, '', $value);
            case 'replace':
                return $argument === null || $argument === ''
                    ? $value
                    : $this->replace($value, $argument, $this->toText($arguments[1] ?? ''));
            case 'truncate':
                return $this->truncate($value, $argument, isset($arguments[1]) ? $this->toText($arguments[1]) : '...');
            case 'slice':
                return $this->slice($value, $argument, $arguments[1] ?? 1);
            case 'truncatewords':
                $length = $argument !== null && ctype_digit($argument) ? max(1, (int) $argument) : 15;
                if ($length >= strlen($value)) {
                    return $value;
                }
                $this->checkSize($length);
                $words = preg_split('/\s+/u', trim($value), $length + 1, PREG_SPLIT_NO_EMPTY);
                if (!$words || count($words) <= $length) {
                    return $value;
                }
                array_pop($words);
                return implode(' ', $words) . $this->toText($arguments[1] ?? '...');
            case 'escape_once':
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            case 'escape':
                return $this->escape($value);
            case 'sha256':
            case 'sha1':
            case 'md5':
            case 'blake3':
                if (!in_array($name, hash_algos(), true)) {
                    throw new TextException((string) __('This server cannot calculate %1.', $name));
                }
                return hash($name, $value);
            case 'base64_encode':
            case 'base64_url_safe_encode':
                $encoded = base64_encode($value);
                return $name === 'base64_encode' ? $encoded : strtr($encoded, '+/', '-_');
            case 'base64_decode':
            case 'base64_url_safe_decode':
                $decoded = base64_decode($name === 'base64_decode' ? $value : strtr($value, '-_', '+/'), true);
                if ($decoded === false || !mb_check_encoding($decoded, 'UTF-8')) {
                    throw new TextException((string) __('This value must be Base64 encoded text.'));
                }
                return $decoded;
            case 'url_decode':
                $decoded = urldecode($value);
                return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $value;
            case 'url_encode':
                return urlencode($value);
            case 'strip_html':
                return trim((string) preg_replace('/<[^>]*>/', '', $value));
            case 'newline_to_br':
                return nl2br($value);
            case 'split':
                if ($value === '') {
                    return [];
                }
                if ($argument === null || $argument === '') {
                    $this->checkSize(mb_strlen($value));
                    return mb_str_split($value);
                }
                $this->checkSize(1 + substr_count($value, $argument));
                return explode($argument, $value);
            case 'default':
                return $value === '' ? (string) $argument : $value;
            case 'number':
                $decimals = $argument !== null && ctype_digit($argument) ? min((int) $argument, self::MAX_DECIMALS) : 2;
                return is_numeric($value) ? number_format((float) $value, $decimals) : $value;
            case 'money':
                return is_numeric($value) ? $this->shopFormat->formatMoney($value, $argument) : $value;
            case 'date':
                return $this->formatDate($value, $argument);
            default:
                return $value;
        }
    }

    /**
     * @param string|array<int, mixed> $value
     * @return string|array<int, mixed>
     */
    private function slice(string|array $value, ?string $start, mixed $length): string|array
    {
        if (!preg_match('/\A-?[0-9]+\z/', (string) $start) || !is_scalar($length) || !ctype_digit((string) $length)) {
            return $value;
        }
        $offset = (int) $start;
        if (is_array($value)) {
            return $offset < -count($value) ? [] : array_slice($value, $offset, (int) $length);
        }
        return $offset < -mb_strlen($value) ? '' : mb_substr($value, $offset, (int) $length);
    }

    private function checkSize(int $count): void
    {
        if ($count > self::MAX_ITEMS) {
            throw new TextException((string) __('A list in this text can have at most %1 items.', self::MAX_ITEMS));
        }
    }

    private function replace(string $value, string $search, string $replacement): string
    {
        if (substr_count($value, $search) * strlen($replacement) > self::MAX_LENGTH) {
            throw new TextException((string) __('The text is getting too long. Shorten what "replace" inserts.'));
        }
        return str_replace($search, $replacement, $value);
    }

    private function truncate(string $value, ?string $length, string $ending): string
    {
        $length = $length !== null && ctype_digit($length) ? (int) $length : 50;
        return mb_strlen($value) <= $length
            ? $value
            : mb_substr($value, 0, max(0, $length - mb_strlen($ending))) . $ending;
    }

    private function calculate(string $name, string $value, ?string $argument): string
    {
        $needsNumber = !in_array($name, ['round', 'floor', 'ceil', 'abs'], true);
        if (!$this->decimal->isNumber($value) || ($needsNumber && !$this->decimal->isNumber($argument))) {
            return $value;
        }
        $argument = (string) $argument;
        if (in_array($name, ['divided_by', 'modulo'], true) && $this->decimal->compare($argument, '0') === 0) {
            return $value;
        }
        return match ($name) {
            'plus' => $this->decimal->add($value, $argument),
            'minus' => $this->decimal->subtract($value, $argument),
            'times' => $this->decimal->multiply($value, $argument),
            'divided_by' => $this->decimal->divide($value, $argument),
            'modulo' => $this->decimal->modulo($value, $argument),
            'round' => $this->decimal->round($value, ctype_digit($argument) ? (int) $argument : 0),
            'floor' => $this->decimal->floor($value),
            'ceil' => $this->decimal->ceil($value),
            'abs' => $this->decimal->abs($value),
            'at_least' => ($this->decimal->compare($value, $argument) < 0 ? $argument : $value),
            'at_most' => ($this->decimal->compare($value, $argument) > 0 ? $argument : $value),
            default => $value,
        };
    }

    private function formatDate(string $value, ?string $format): string
    {
        if ($value === '' || strtotime($value) === false) {
            return $value;
        }
        $date = $this->shopFormat->parseDate($value);
        $format = $format === null || $format === '' ? 'Y-m-d H:i:s' : $format;
        if (str_contains($format, '%')) {
            // Letters around the codes are text, not PHP format characters
            $format = (string) preg_replace_callback(
                '/%-?[a-zA-Z%]|[a-zA-Z\\\\]/',
                static fn (array $match): string => self::STRFTIME[$match[0]] ?? '\\' . implode('\\', str_split($match[0])),
                $format
            );
        }
        return $this->shopFormat->formatDate($date, $format);
    }

    /**
     * date_plus: "2 weeks", 3600 (seconds) or "P1Y2D"; plus_days: 3
     */
    private function moveDate(string $name, string $value, ?string $amount): string
    {
        $amount = trim((string) $amount);
        $amount = str_ends_with($name, '_days') ? $amount . ' days' : $amount;
        try {
            $date = $value === '' ? null : new \DateTimeImmutable($value);
            if ($date === null) {
                return $value;
            }
            $interval = match (true) {
                preg_match('/^P/', $amount) === 1 => new \DateInterval($amount),
                preg_match('/^\d+$/', $amount) === 1 => new \DateInterval('PT' . $amount . 'S'),
                preg_match('/^\d+ ?(' . self::DATE_UNITS . ')s?$/i', $amount) === 1
                    => \DateInterval::createFromDateString($amount),
                default => null,
            };
        } catch (\Exception) {
            return $value;
        }
        if (!$interval instanceof \DateInterval) {
            return $value;
        }
        $date = in_array($name, ['date_plus', 'plus_days'], true) ? $date->add($interval) : $date->sub($interval);
        return $date->format(preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? 'Y-m-d' : 'Y-m-d H:i:s');
    }

    /**
     * @param array<int|string, mixed> $value
     * @param array<int, mixed> $arguments
     */
    private function applyToList(string $name, array $value, ?string $argument, array $arguments): mixed
    {
        $list = array_values($value);
        switch ($name) {
            case 'count':
            case 'size':
                return (string) count($list);
            case 'pluck':
            case 'map':
                return $this->getColumn($list, (string) $argument);
            case 'compact':
                return array_values(array_filter($list, static fn (mixed $item): bool => $item !== null));
            case 'slice':
                return $this->slice($list, $argument, $arguments[1] ?? 1);
            case 'join':
                $length = max(0, count($list) - 1) * strlen((string) $argument);
                foreach ($list as $index => $item) {
                    $list[$index] = $this->toCell($item);
                    $length += strlen($list[$index]);
                    if ($length > self::MAX_LENGTH) {
                        throw new TextException((string) __('This list is too long to join. Select fewer items.'));
                    }
                }
                return implode((string) $argument, $list);
            case 'first':
                return $list[0] ?? '';
            case 'last':
                return $list === [] ? '' : $list[count($list) - 1];
            case 'reverse':
                return array_reverse($list);
            case 'sort_natural':
                usort($list, fn (mixed $a, mixed $b): int => $this->order($a, $b, $argument, true));
                return $list;
            case 'sort':
                usort($list, fn (mixed $a, mixed $b): int => $this->order($a, $b, $argument));
                return $list;
            case 'uniq':
                return $this->uniq($list, $argument);
            case 'where':
            case 'reject':
            case 'find':
            case 'find_index':
            case 'has':
                return $this->select($list, $name, (string) $argument, $arguments);
            case 'sum':
                $sum = '0';
                foreach ($argument === null ? $list : $this->getColumn($list, $argument) as $number) {
                    $sum = $this->decimal->isNumber($number) ? $this->decimal->add($sum, (string) $number) : $sum;
                }
                return $sum;
            default:
                return $value;
        }
    }

    /**
     * @param array<int, mixed> $list
     * @return array<int, mixed>
     */
    private function getColumn(array $list, string $field): array
    {
        $column = [];
        foreach ($list as $row) {
            if (is_array($row) && array_key_exists($field, $row)) {
                $column[] = $row[$field];
            }
        }
        return $column;
    }

    /**
     * Match once per row with the shop's existing comparison rules. A
     * single-result filter can stop as soon as the first row matches.
     *
     * @param array<int, mixed> $list
     * @param array<int, mixed> $arguments
     */
    private function select(array $list, string $name, string $property, array $arguments): mixed
    {
        $expected = array_key_exists(1, $arguments) ? $this->toText($arguments[1]) : null;
        $matches = [];
        foreach ($list as $index => $row) {
            $field = is_array($row) ? ($row[$property] ?? null) : null;
            $match = $expected === null
                ? !in_array($field, [null, '', false, 0, '0'], true)
                : $this->comparator->matches($field, '==', $expected);
            if ($name === 'where' || $name === 'reject') {
                if ($match === ($name === 'where')) {
                    $matches[] = $row;
                }
            } elseif ($match) {
                return match ($name) {
                    'find' => $row,
                    'find_index' => (string) $index,
                    default => true,
                };
            }
        }
        return match ($name) {
            'find', 'find_index' => null,
            'has' => false,
            default => $matches,
        };
    }

    /**
     * Numbers by size, everything else by the alphabet
     */
    private function order(mixed $a, mixed $b, ?string $field, bool $alphabetical = false): int
    {
        if ($field !== null) {
            $a = is_array($a) ? ($a[$field] ?? null) : null;
            $b = is_array($b) ? ($b[$field] ?? null) : null;
        }
        $a = $this->toCell($a);
        $b = $this->toCell($b);
        if ($alphabetical) {
            return strcmp(mb_strtolower($a), mb_strtolower($b));
        }
        return is_numeric($a) && is_numeric($b) ? (float) $a <=> (float) $b : strnatcasecmp($a, $b);
    }

    /**
     * @param array<int, mixed> $list
     * @return array<int, mixed>
     */
    private function uniq(array $list, ?string $field): array
    {
        $seen = [];
        foreach ($list as $entry) {
            $key = $field !== null && is_array($entry) ? ($entry[$field] ?? null) : $entry;
            $seen[(string) json_encode($key)] ??= $entry;
        }
        return array_values($seen);
    }

    /**
     * A link that is easy to hit on a phone. Without HTML the address follows the text.
     */
    private function renderLink(string $address, string $label, bool $useHtml, bool $isButton): string
    {
        if (!$this->isAddress($address)) {
            return $address;
        }
        $label = $label === '' ? $address : $label;
        if (!$useHtml) {
            return $label === $address ? $address : $label . ': ' . $address;
        }
        return sprintf(
            '<a href="%s"%s>%s</a>',
            $this->escape($address),
            $isButton ? ' style="' . self::BUTTON . '"' : '',
            $this->escape($label)
        );
    }

    private function isAddress(string $value): bool
    {
        return preg_match('#^https?://[^\s"\'<>]+$#i', $value) === 1;
    }

    /**
     * An entry of a list as text; nested lists are left out
     */
    private function toCell(mixed $value): string
    {
        return is_array($value) ? '' : $this->toText($value);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
