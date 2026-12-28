<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

/**
 * Splits a text into plain parts, placeholders and tags, with the names and
 * the syntax of Liquid:
 *
 *   {{ trigger.grand_total | times: 0.1 | round: 2 }}
 *   {% if trigger.grand_total > 100 and trigger.coupon_code %} … {% elsif … %} … {% else %} … {% endif %}
 *   {% for item in trigger.items %} … {% endfor %}   (limit: 5, offset: 2, reversed)
 *
 * Whatever isn't exactly that stays as it is: {{var x}} of an email template
 * and unknown {% tags %} pass through untouched.
 */
class Parser
{
    private const NAME = '-?\d+(?:\.\d+)?(?![\w.])|[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_\-]+|\[\d+\])*';
    private const VALUE = '(?:"[^"]*"|\'[^\']*\'|' . self::NAME . ')';
    // *+ and ++ never go back, so a long text with a typo can't make the search give up
    private const FILTER = '(?:\s*\|\s*[a-z0-9_]++(?:\s*:\s*' . self::VALUE . '(?:\s*,\s*' . self::VALUE . ')*+)?+)';
    private const TOKEN = '/\{\{(?<ltrim>-?)\s*(?<value>"[^"{}]*"|\'[^\'{}]*\'|' . self::NAME . ')(?<filters>' . self::FILTER . '*+)\s*(?<rtrim>-?)\}\}'
        . '|\{%(?<tltrim>-?)\s*(?<tag>if|elsif|else|endif|for|endfor)\b(?<markup>(?:"[^"]*+"|\'[^\']*+\'|[^%"\'-]|-(?!%\})|%(?!\}))*+)'
        . '(?<trtrim>-?)%\}/';
    private const FOR = '/^\s*([a-zA-Z_][a-zA-Z0-9_]*)\s+in\s+(' . self::VALUE . ')((?:\s+(?:limit|offset)\s*:\s*\d+|\s+reversed)*)\s*$/';
    private const CONDITION = '/\s*(?:(==|!=|<>|>=|<=|>|<|contains\b)|(and\b|or\b)|(' . self::VALUE . '))/A';
    private const CLOSING_TAGS = ['if' => ['elsif', 'else', 'endif'], 'for' => ['else', 'endfor']];
    /** Anywhere in a placeholder or tag: {{ "x" | append: secrets.key }}, {% if secrets.key … %} */
    private const SECRET = '/(?<![\w.])secrets\s*[.\[]/';
    private const MAX_DEPTH = 10;

    /** @var array<string, array<int, mixed>> */
    private array $parsed = [];

    /**
     * Placeholders and tags end where the parser ends them: a quoted "}}" doesn't
     */
    public static function usesSecrets(string $text): bool
    {
        if (!str_contains($text, 'secrets')) {
            return false;
        }
        preg_match_all(self::TOKEN, $text, $matches);

        return preg_last_error() !== PREG_NO_ERROR
            || preg_match(self::SECRET, implode("\n", $matches[0])) === 1;
    }

    /**
     * @return array<int, mixed> nodes: plain text, or [kind, ...]
     * @throws TextException when tags don't fit together
     */
    public function parse(string $text): array
    {
        if (count($this->parsed) > 50) {
            $this->parsed = [];
        }
        return $this->parsed[$text] ??= $this->doParse($text);
    }

    /**
     * @return array<int, mixed>
     */
    private function doParse(string $text): array
    {
        $position = 0;
        return $this->parseBlock($this->tokenize($text), $position, null, 0);
    }

    /**
     * @return array<int, string|array{0: string, 1: string, 2: string}> plain text, or [tag or "=", markup, filters]
     */
    private function tokenize(string $text): array
    {
        $tokens = [];
        $offset = 0;
        $trimNext = false;
        while (preg_match(self::TOKEN, $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            [$token, $start] = $match[0];
            $end = $start + strlen($token);
            $plain = substr($text, $offset, $start - $offset);
            $tag = $match['tag'][0];

            if ($trimNext) {
                $plain = ltrim($plain);
            }
            // A line with nothing but a tag leaves no empty line behind
            $lineStart = (int) strrpos($text, "\n", $start - strlen($text));
            if ($tag !== null
                && trim(substr($text, $lineStart, $start - $lineStart)) === ''
                && preg_match('/\G[ \t]*(?:\r?\n|$)/D', $text, $after, 0, $end)
            ) {
                $plain = rtrim($plain, " \t");
                $end += strlen($after[0]);
            }
            if (($match['ltrim'][0] ?? '') === '-' || ($match['tltrim'][0] ?? '') === '-') {
                $plain = rtrim($plain);
            }
            $trimNext = ($match['rtrim'][0] ?? '') === '-' || ($match['trtrim'][0] ?? '') === '-';

            if ($plain !== '') {
                $tokens[] = $plain;
            }
            $tokens[] = $tag === null
                ? ['=', (string) $match['value'][0], (string) $match['filters'][0]]
                : [$tag, (string) $match['markup'][0], ''];
            $offset = $end;
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            throw new TextException((string) __('The text is too complicated to be read. Split it up.'));
        }
        $rest = substr($text, $offset);
        $rest = $trimNext ? ltrim($rest) : $rest;
        if ($rest !== '') {
            $tokens[] = $rest;
        }
        return $tokens;
    }

    /**
     * @param array<int, string|array{0: string, 1: string, 2: string}> $tokens
     * @param string|null $openTag the tag this block belongs to
     * @return array<int, mixed>
     */
    private function parseBlock(array $tokens, int &$position, ?string $openTag, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new TextException((string) __('The text nests too many {% if %} and {% for %}.'));
        }
        $nodes = [];
        while (isset($tokens[$position])) {
            $token = $tokens[$position];
            if (is_string($token)) {
                $nodes[] = $token;
                $position++;
                continue;
            }
            [$tag, $markup, $filters] = $token;
            switch ($tag) {
                case '=':
                    $nodes[] = ['output', $markup, $this->parseFilters($filters)];
                    $position++;
                    break;
                case 'if':
                    $nodes[] = $this->parseIf($tokens, $position, $depth);
                    break;
                case 'for':
                    $nodes[] = $this->parseFor($tokens, $position, $depth);
                    break;
                default:
                    if (in_array($tag, self::CLOSING_TAGS[(string) $openTag] ?? [], true)) {
                        return $nodes;
                    }
                    throw new TextException((string) __(
                        'The text has a {% %1 %} that doesn\'t belong to anything.',
                        $tag
                    ));
            }
        }
        if ($openTag !== null) {
            throw new TextException((string) __('The text has a {% %1 %} without its {% end%1 %}.', $openTag));
        }
        return $nodes;
    }

    /**
     * @param array<int, string|array{0: string, 1: string, 2: string}> $tokens
     * @return array{0: string, 1: array<int, array{0: array<int|string, mixed>|null, 1: array<int|string, mixed>}>}
     */
    private function parseIf(array $tokens, int &$position, int $depth): array
    {
        $branches = [];
        do {
            [$tag, $markup] = $tokens[$position++];
            if ($tag === 'endif') {
                return ['if', $branches];
            }
            if ($branches !== [] && end($branches)[0] === null) {
                throw new TextException((string) __('Nothing can follow {% else %} but {% endif %}.'));
            }
            $condition = $tag === 'else' ? null : $this->parseCondition($markup);
            $branches[] = [$condition, $this->parseBlock($tokens, $position, 'if', $depth + 1)];
        } while (true);
    }

    /**
     * @param array<int, string|array{0: string, 1: string, 2: string}> $tokens
     * @return array{0: string, 1: string, 2: string, 3: array<string, int|bool>, 4: array<int|string, mixed>, 5: array<int|string, mixed>}
     */
    private function parseFor(array $tokens, int &$position, int $depth): array
    {
        $markup = $tokens[$position++][1];
        if (!preg_match(self::FOR, $markup, $match)) {
            throw new TextException((string) __(
                '"%1" is not a repeat. Write for example {% for item in trigger.items %}.',
                trim($markup)
            ));
        }
        $options = ['reversed' => str_contains($match[3], 'reversed')];
        foreach (['limit', 'offset'] as $option) {
            if (preg_match('/' . $option . '\s*:\s*(\d+)/', $match[3], $number)) {
                $options[$option] = (int) $number[1];
            }
        }
        $body = $this->parseBlock($tokens, $position, 'for', $depth + 1);
        $otherwise = [];
        if ($tokens[$position++][0] === 'else') {
            $otherwise = $this->parseBlock($tokens, $position, 'for', $depth + 1);
            if ($tokens[$position++][0] !== 'endfor') {
                throw new TextException((string) __('Nothing can follow {% else %} but {% endfor %}.'));
            }
        }
        return ['for', $match[1], $match[2], $options, $body, $otherwise];
    }

    /**
     * @return array<int, array{0: string, 1: string[]}> filter name and its raw arguments
     */
    private function parseFilters(string $markup): array
    {
        $filters = [];
        preg_match_all('/' . self::FILTER . '/', $markup, $matches);
        foreach ($matches[0] as $filter) {
            preg_match('/\|\s*([a-z0-9_]+)/', $filter, $name);
            $arguments = substr($filter, (int) strpos($filter, $name[1]) + strlen($name[1]));
            preg_match_all('/' . self::VALUE . '/', $arguments, $values);
            if (str_starts_with($name[1], 'hmac_')) {
                if (!in_array($name[1], ['hmac_sha256', 'hmac_sha1'], true)
                    || count($values[0]) !== 1
                    || !preg_match('/\Asecrets\.[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/i', $values[0][0])
                    || !str_starts_with($values[0][0], 'secrets.')
                ) {
                    throw new TextException((string) __(
                        'Choose a stored signing key, for example hmac_sha256: secrets.delivery.'
                    ));
                }
            }
            if ($name[1] === 'blake3' && !in_array('blake3', hash_algos(), true)) {
                throw new TextException((string) __('This server cannot calculate %1.', $name[1]));
            }
            $filters[] = [$name[1], $values[0]];
        }
        return $filters;
    }

    /**
     * Comparisons joined by "and" and "or"; "and" binds tighter
     *
     * @return array<int, array<int, array{0: string, 1: ?string, 2: ?string}>> any of (all of (left, operator, right))
     */
    private function parseCondition(string $markup): array
    {
        $any = [];
        $all = [];
        $offset = 0;
        $error = fn (): TextException => new TextException((string) __(
            '"%1" is not a condition. Write for example {% if trigger.grand_total > 100 %}.',
            trim($markup)
        ));
        while (true) {
            $left = $this->nextConditionToken($markup, $offset);
            if ($left === null || $left[0] !== 'value') {
                throw $error();
            }
            $comparison = [$left[1], null, null];
            $next = $this->nextConditionToken($markup, $offset);
            if ($next !== null && $next[0] === 'operator') {
                $right = $this->nextConditionToken($markup, $offset);
                if ($right === null || $right[0] !== 'value') {
                    throw $error();
                }
                $comparison = [$left[1], $next[1] === '<>' ? '!=' : $next[1], $right[1]];
                $next = $this->nextConditionToken($markup, $offset);
            }
            $all[] = $comparison;
            if ($next === null) {
                if (trim(substr($markup, $offset)) !== '') {
                    throw $error();
                }
                return [...$any, $all];
            }
            if ($next[0] !== 'join') {
                throw $error();
            }
            if ($next[1] === 'or') {
                $any[] = $all;
                $all = [];
            }
        }
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function nextConditionToken(string $markup, int &$offset): ?array
    {
        if (!preg_match(self::CONDITION, $markup, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
            return null;
        }
        $offset += strlen((string) $match[0]);
        return match (true) {
            $match[1] !== null => ['operator', $match[1]],
            $match[2] !== null => ['join', $match[2]],
            default => ['value', (string) $match[3]],
        };
    }
}
