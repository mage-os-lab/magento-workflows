<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Variable\EmailText;
use MageOS\Workflows\Model\Variable\ItemList;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\ValueReader;

/**
 * Fills a parsed text with values. Reads nothing but what the lookup gives it
 * and never runs code, so a merchant's text can't do more than print values.
 */
class Renderer
{
    private const MAX_REPEATS = 10000;
    private const MAX_LENGTH = 2000000;
    private const PICTURE_WIDTH = 240;
    private const SIGNING_FILTERS = ['hmac_sha256', 'hmac_sha1', 'sha256', 'sha1', 'md5', 'blake3'];
    private const LITERALS = ['true' => true, 'false' => false, 'nil' => null, 'null' => null, 'empty' => '', 'blank' => ''];

    private int $repeats = 0;
    private int $length = 0;
    private bool $isInAddress = false;

    /** Whether the text so far ends inside a tag, such as <img src=" */
    private bool $isInTag = false;

    /** @var array<string, mixed> variables of the surrounding repeats */
    private array $locals = [];

    /**
     * @param \Closure(string): mixed $lookup value of a variable path
     * @param (\Closure(string, bool): string)|null $write what a value becomes in the text, by default itself.
     *     The second argument tells that a filter made it safe HTML.
     * @param bool $useHtml whether tables and pictures are HTML, or lines and addresses
     * @param ValueReader|null $reader for a text that people read, others get the values as they are
     * @param (\Closure(string): string)|null $writeText what the text around the values becomes, by default itself
     * @param (\Closure(string, string, string): string)|null $sign named algorithm, stored key name, payload
     * @param (\Closure(string, mixed): ?string)|null $currencyOf the currency of an amount, null for that of the shop
     */
    public function __construct(
        private readonly \Closure $lookup,
        private readonly Filters $filters,
        private readonly ValueComparator $comparator,
        private readonly ?\Closure $write = null,
        private readonly bool $useHtml = false,
        private readonly ?ValueReader $reader = null,
        private readonly ?\Closure $writeText = null,
        private readonly ?\Closure $currencyOf = null,
        private readonly ?\Closure $sign = null
    ) {
    }

    /**
     * @param array<int, mixed> $nodes from Parser::parse()
     * @throws TextException when the text gets out of hand
     */
    public function render(array $nodes): string
    {
        $parts = [];
        foreach ($nodes as $node) {
            if (is_string($node)) {
                // A value right behind https://shop.test/ is a part of the address
                $this->isInAddress = preg_match('#://[^\s"\'<>]*$#', $node) === 1
                    || ($this->isInAddress && preg_match('/[\s"\'<>]/', $node) !== 1);
                $this->isInTag = preg_match('/<[^<>]*$/', $node) === 1
                    || ($this->isInTag && !str_contains($node, '>'));
            }
            $part = is_string($node) ? $node : match ($node[0]) {
                'output' => $this->renderOutput($node[1], $node[2]),
                'if' => $this->renderIf($node[1]),
                'for' => $this->renderFor($node),
                default => '',
            };
            if (is_string($node) || $node[0] === 'output') {
                $this->length += strlen($part);
                if ($this->length > self::MAX_LENGTH) {
                    throw new TextException((string) __('The text is getting too long. Shorten the list it repeats.'));
                }
            }
            $parts[] = $part;
        }
        if ($this->reader !== null) {
            $this->closeGaps($nodes, $parts);
        }
        foreach ($nodes as $index => $node) {
            $parts[$index] = is_string($node) ? $this->writeText($parts[$index]) : $parts[$index];
        }
        return implode('', $parts);
    }

    /**
     * A value that is empty leaves no gap: "Hello [first name]," is "Hello," for a guest
     *
     * @param array<int, mixed> $nodes
     * @param array<int, string> $parts of the text, one per node
     */
    private function closeGaps(array $nodes, array &$parts): void
    {
        $last = null;
        foreach ($nodes as $index => $node) {
            if (is_string($node) || $node[0] !== 'output' || $parts[$index] !== '') {
                $last = $parts[$index] === '' ? $last : $index;
                continue;
            }
            $next = $index + 1;
            if (!is_string($nodes[$next] ?? '') || ($last !== null && !is_string($nodes[$last]))) {
                continue;
            }
            $before = $last === null ? '' : $parts[$last];
            $after = $parts[$next] ?? '';
            if (str_ends_with($before, '(') && str_starts_with($after, ')')) {
                $before = rtrim(substr($before, 0, -1), ' ');
                $after = substr($after, 1);
            } elseif (preg_match('/(^|\n)$/', $before) === 1 && str_starts_with($after, "\n")) {
                // It had a line of its own
                $after = (string) preg_replace(str_ends_with($before, "\n\n") ? '/^\n{1,2}/' : '/^\n/', '', $after);
            } elseif (preg_match('/(^|[\s>])$/', $before) === 1) {
                // At the start of a line, and behind "Customer: ", no comma is left either
                $gap = preg_match('/(^|[\n>]|: )$/', $before) === 1 ? '/^(?:[,;] ?| )/' : '/^ /';
                $after = (string) preg_replace($gap, '', $after);
                $isEnd = $after === '' ? !isset($nodes[$next + 1]) : preg_match('/^[\s,.;:!?)<]/', $after) === 1;
                $before = $isEnd ? (string) preg_replace('/,? *$/', '', $before) : $before;
            }
            if ($last !== null) {
                $parts[$last] = $before;
            }
            if (isset($nodes[$next])) {
                $parts[$next] = $after;
            }
        }
    }

    private function writeText(string $text): string
    {
        return $this->writeText === null ? $text : ($this->writeText)($text);
    }

    /**
     * @param array<int, array{0: string, 1: string[]}> $filters
     */
    private function renderOutput(string $value, array $filters): string
    {
        $isLiteral = preg_match('/^["\'\-\d]/', $value) === 1;
        $path = $value;
        $value = $isLiteral ? $this->getValue($value) : $this->getVariable($value);
        $this->refuseListToSign($filters[0][0] ?? '', $value);
        // A list is only of use to a filter for lists. Without one it prints nothing.
        if (is_array($value) && ($filters === [] || !$this->filters->takesList($filters[0][0]))) {
            $value = '';
        }
        // "json" passes on the data for other programs, all other filters are for people
        if (is_array($value) && $filters[0][0] !== 'json') {
            $value = ItemList::from($value) ?? $value;
        }
        if (!$isLiteral && $this->reader !== null && !$this->isInAddress && !is_array($value)
            && ($filters === [] || $this->filters->takesReadable($filters[0][0]))
        ) {
            $value = $this->reader->read($this->normalizePath($path), $value, $this->getLocalRecord($path));
        }
        $isHtml = false;
        foreach ($filters as [$name, $arguments]) {
            $this->refuseListToSign($name, $value);
            if ($name === 'money' && $arguments === [] && !$isLiteral && $this->currencyOf !== null) {
                // An order in francs stays one in a shop that counts in euros
                $currency = ($this->currencyOf)($this->normalizePath($path), $this->getLocalRecord($path));
                $arguments = $currency === null ? [] : ['"' . $currency . '"'];
            }
            if ($name === 'hmac_sha256' || $name === 'hmac_sha1') {
                // A loop variable named "secrets" must never supply a signing key.
                if ($this->sign === null) {
                    throw new TextException((string) __('Choose text to sign. Use the json filter for a list.'));
                }
                $value = ($this->sign)(
                    $name === 'hmac_sha256' ? 'sha256' : 'sha1',
                    substr($arguments[0], strlen('secrets.')),
                    $this->filters->toText($value)
                );
                $isHtml = false;
                continue;
            }
            $before = $value;
            $value = $this->filters->apply(
                $name,
                $value,
                array_map([$this, 'getValue'], $arguments),
                $this->useHtml,
                $this->reader
            );
            if (is_string($value) && strlen($value) > self::MAX_LENGTH) {
                throw new TextException((string) __('The text is getting too long. Shorten what "%1" adds.', $name));
            }
            // A default behind a table changes nothing, unless the table is empty
            $isHtml = $this->filters->writesHtml($name, $before, $this->useHtml) || ($isHtml && $value === $before);
        }
        $text = $this->filters->toText($value);
        if ($text !== '' && $this->useHtml && $filters === [] && $this->isPicture($path, $text)) {
            $name = $this->getVariable((string) preg_replace('/\w+$/', 'name', $this->normalizePath($path)));
            $text = EmailText::writePicture($text, is_scalar($name) ? (string) $name : '', self::PICTURE_WIDTH);
            $isHtml = true;
        }
        return $this->write === null ? $text : ($this->write)($text, $isHtml);
    }

    /**
     * Other filters leave a list as it is. Here that would show what the merchant wanted to hide.
     */
    private function refuseListToSign(string $filter, mixed $value): void
    {
        if (is_array($value) && in_array($filter, self::SIGNING_FILTERS, true)) {
            throw new TextException((string) __('Choose text to sign. Use the json filter for a list.'));
        }
    }

    /**
     * Whether people get to see a picture here instead of its address
     */
    private function isPicture(string $path, string $text): bool
    {
        return !$this->isInAddress && !$this->isInTag && $this->reader?->getKind(
            $this->normalizePath($path),
            $text,
            $this->getLocalRecord($path)
        ) === ReadableValue::PICTURE;
    }

    /**
     * @param array<int, array{0: array<int|string, mixed>|null, 1: array<int|string, mixed>}> $branches
     */
    private function renderIf(array $branches): string
    {
        foreach ($branches as [$condition, $nodes]) {
            if ($condition === null || $this->isTrue($condition)) {
                return $this->render($nodes);
            }
        }
        return '';
    }

    /**
     * @param array<int, mixed> $node
     */
    private function renderFor(array $node): string
    {
        [, $name, $source, $options, $body, $otherwise] = $node;
        $list = array_slice(
            ItemList::from($this->getValue($source)) ?? [],
            (int) ($options['offset'] ?? 0),
            $options['limit'] ?? null
        );
        if ($list === []) {
            return $this->render($otherwise);
        }
        $list = $options['reversed'] ? array_reverse($list) : $list;

        $outer = $this->locals;
        $count = count($list);
        $text = '';
        foreach ($list as $index => $item) {
            if (++$this->repeats > self::MAX_REPEATS) {
                throw new TextException((string) __(
                    'The text repeats more than %1 times. Shorten the list, for example with "limit: 100".',
                    self::MAX_REPEATS
                ));
            }
            $this->locals = [
                $name => $item,
                'forloop' => [
                    'index' => $index + 1,
                    'index0' => $index,
                    'length' => $count,
                    'first' => $index === 0,
                    'last' => $index === $count - 1,
                ],
            ] + $outer;
            $text .= $this->render($body);
        }
        $this->locals = $outer;
        return $text;
    }

    /**
     * @param array<int, array<int, array{0: string, 1: ?string, 2: ?string}>> $condition any of (all of (…))
     */
    private function isTrue(array $condition): bool
    {
        foreach ($condition as $all) {
            $matches = true;
            foreach ($all as $comparison) {
                $matches = $matches && $this->compares(...$comparison);
            }
            if ($matches) {
                return true;
            }
        }
        return false;
    }

    private function compares(string $left, ?string $operator, ?string $right): bool
    {
        $actual = $this->getValue($left);
        if ($operator === null) {
            return $this->hasValue($actual);
        }
        if (in_array($right, ['nil', 'null', 'empty', 'blank'], true)) {
            return $this->comparator->isEmpty($actual) === ($operator === '==');
        }
        $expected = $this->getValue((string) $right);
        if (is_bool($expected)) {
            return ($this->hasValue($actual) === $expected) === ($operator === '==');
        }
        return $this->comparator->matches(
            $actual,
            $operator === 'contains' ? '{}' : $operator,
            $this->filters->toText($expected)
        );
    }

    /**
     * Nothing, 0 and an empty list count as "no": shop data says 0 where it means no
     */
    private function hasValue(mixed $value): bool
    {
        return !$this->comparator->isEmpty($value) && !(is_numeric($value) && (float) $value === 0.0) && $value !== false;
    }

    private function getValue(string $expression): mixed
    {
        if ($expression[0] === '"' || $expression[0] === "'") {
            return substr($expression, 1, -1);
        }
        if (is_numeric($expression)) {
            return $expression;
        }
        return array_key_exists($expression, self::LITERALS)
            ? self::LITERALS[$expression]
            : $this->getVariable($expression);
    }

    /**
     * items[0].sku as items.0.sku
     */
    private function normalizePath(string $path): string
    {
        return (string) preg_replace('/\[(\d+)\]/', '.$1', $path);
    }

    /**
     * The entry of a {% for %} that has this field, null for a value of the run
     *
     * @return array<array-key, mixed>|null
     */
    private function getLocalRecord(string $path): ?array
    {
        $segments = explode('.', $this->normalizePath($path));
        if (!array_key_exists($segments[0], $this->locals)) {
            return null;
        }
        $record = $this->walk($this->locals[$segments[0]], array_slice($segments, 1, -1));

        return count($segments) > 1 && is_array($record) ? $record : [];
    }

    private function getVariable(string $path): mixed
    {
        $path = $this->normalizePath($path);
        $segments = explode('.', $path);
        $root = array_shift($segments);
        $value = array_key_exists($root, $this->locals)
            ? $this->walk($this->locals[$root], $segments)
            : ($this->lookup)($path);

        // As in Liquid: trigger.items.size, trigger.items.first.sku
        if ($value === null && preg_match('/^(.+?)\.(size|first|last)(?:\.(.+))?$/', $path, $match)) {
            $list = ItemList::from($this->getVariable($match[1]));
            $value = match (true) {
                $list === null => null,
                $match[2] === 'size' => count($list),
                default => $list === [] ? null : $list[$match[2] === 'first' ? 0 : count($list) - 1],
            };
            return $this->walk($value, isset($match[3]) ? explode('.', $match[3]) : []);
        }
        return $value;
    }

    /**
     * @param string[] $segments
     */
    private function walk(mixed $value, array $segments): mixed
    {
        foreach ($segments as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        return $value;
    }
}
