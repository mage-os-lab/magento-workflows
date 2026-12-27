<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * Takes stored keys out of texts: errors, results of steps, log messages.
 *
 * Remembers every key this process has read (ConnectionStore reports
 * them), so it costs nothing until a workflow uses one. Finds a key the way it
 * was stored, and the way an address, a header, JSON or HTML would write it.
 *
 * Texts for people lose every known key. The result of a step only loses the
 * keys the step itself has read: later steps work with it, and a key like
 * "info" must not change the address of a customer.
 */
class SecretMask
{
    /** A shorter one would blank out half of every text */
    private const MIN_LENGTH = 4;

    /** Keys and certificates over many lines are only looked for as they are */
    private const MAX_PATTERN_LENGTH = 1000;

    /** What is left of a key at the end of a shortened text */
    private const MIN_CUT_LENGTH = 8;
    private const CUT_OFF = '/^(?:$|\.\.\.|…| \(truncated)/';

    private const MASK = '***%s***';

    /** @var array<string, string> value => name, longest first */
    private array $known = [];

    /** @var array<string, string> value => regular expression, in the same order */
    private array $patterns = [];

    /** @var array<string, true> names of the keys that were read since the step began */
    private array $read = [];

    /** @var array<string, true> signatures are unique to a request and expire with its step */
    private array $signatures = [];

    /** Bound masking work and memory even when a template signs values inside a loop. */
    public function rememberSignature(string $digest): void
    {
        if (isset($this->known[$digest])) {
            $this->read[$this->known[$digest]] = true;
            return;
        }
        if (count($this->signatures) >= 32) {
            throw new \MageOS\Workflows\Model\Text\TextException(
                (string) __('Use at most 32 different signatures in a step.')
            );
        }
        $this->read['signature'] = true;
        $this->signatures[$digest] = true;
        $this->known[$digest] = 'signature';
        $this->patterns[$digest] = $this->toPattern($digest);
    }

    public function remember(string $name, string $value): void
    {
        $value = trim($value);
        if (strlen($value) < self::MIN_LENGTH) {
            return;
        }
        $this->read[$this->known[$value] ?? $name] = true;
        if (isset($this->known[$value])) {
            return;
        }
        $this->known[$value] = $name;
        // A login or an address with a key in it: servers repeat only the second part
        if (preg_match('~^(?:https?://[^/?#]+|[^:/\s]+:)(\S{6,})$~', $value, $parts)) {
            $this->known += [$parts[1] => $name];
        }
        uksort($this->known, static fn ($a, $b): int => strlen((string)$b) <=> strlen((string)$a));

        $this->patterns = [];
        foreach (array_keys($this->known) as $known) {
            $this->patterns[$known] = $this->toPattern((string)$known);
        }
    }

    /**
     * Before the settings of a step are filled in
     */
    public function startStep(): void
    {
        foreach ($this->signatures as $digest => $_) {
            unset($this->known[$digest], $this->patterns[$digest]);
        }
        $this->signatures = [];
        $this->read = [];
    }

    public function isEmpty(): bool
    {
        return $this->known === [];
    }

    public function hide(string $text): string
    {
        return $this->replace($text, $this->known);
    }

    /**
     * The same for everything in an array
     *
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    public function hideIn(array $data): array
    {
        return $this->replaceIn($data, $this->known);
    }

    public function hideInResult(ActionResultInterface $result): ActionResultInterface
    {
        $keys = array_filter($this->known, fn (string $name): bool => isset($this->read[$name]));

        return $keys === [] ? $result : new ActionResult(
            $result->getStatus(),
            $this->replaceIn($result->getOutput(), $keys),
            $result->isRetryable(),
            $result->getError() === null ? null : $this->replace($result->getError(), $keys)
        );
    }

    /**
     * @param array<string, string> $keys value => name
     */
    private function replace(string $text, array $keys): string
    {
        if ($keys === [] || $text === '') {
            return $text;
        }
        $masks = array_map(static fn (string $name): string => sprintf(self::MASK, $name), $keys);
        $text = preg_replace(array_intersect_key($this->patterns, $keys), $masks, $text)
            ?? implode(', ', array_unique($masks));
        foreach ($masks as $value => $mask) {
            $text = $this->hideCutOff($text, (string)$value, $mask);
        }
        return $text;
    }

    /**
     * @param array<int|string, mixed> $data
     * @param array<string, string> $keys value => name
     * @return array<int|string, mixed>
     */
    private function replaceIn(array $data, array $keys): array
    {
        if ($keys === []) {
            return $data;
        }
        $clean = [];
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $value = $this->replaceIn($value, $keys);
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                // An answer can have the key as a number
                $text = $this->replace((string)$value, $keys);
                $value = $text === (string)$value ? $value : $text;
            }
            $clean[$this->replace((string)$field, $keys)] = $value;
        }
        return $clean;
    }

    private function toPattern(string $value): string
    {
        $encoded = rtrim(base64_encode($value), '=');
        $encoded = '(?:' . preg_quote($encoded, '~') . '|' . preg_quote(strtr($encoded, '+/', '-_'), '~') . ')=*';
        if (strlen($value) > self::MAX_PATTERN_LENGTH) {
            $forms = array_unique([$value, substr((string)json_encode($value), 1, -1), rawurlencode($value)]);
            return '~' . implode('|', [...array_map(static fn (string $form) => preg_quote($form, '~'), $forms), $encoded])
                . '~';
        }
        $characters = mb_check_encoding($value, 'UTF-8') ? mb_str_split($value, 1, 'UTF-8') : str_split($value);
        // Host names lose their capital letters
        return '~(?i:' . implode('', array_map($this->toCharacterPattern(...), $characters)) . ')|' . $encoded . '~';
    }

    /**
     * One character in all the ways it can be written
     */
    private function toCharacterPattern(string $character): string
    {
        if (ctype_space($character)) {
            return '(?:\s|\+|%(?:20|0a|0d|09)|\\\\[nrt])';
        }
        if (ctype_alnum($character)) {
            return $character;
        }
        $forms = [
            // Escaped first, or the backslash in front would stay behind
            substr((string)json_encode($character, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1),
            $character,
            '%' . implode('%', str_split(bin2hex($character), 2)),
            htmlspecialchars($character, ENT_QUOTES | ENT_SUBSTITUTE),
        ];
        return '(?:' . implode('|', array_map(
            static fn (string $form) => preg_quote($form, '~'),
            array_unique($forms)
        )) . ')';
    }

    /**
     * A text that was shortened can end within a key
     */
    private function hideCutOff(string $text, string $value, string $mask): string
    {
        $start = substr($value, 0, self::MIN_CUT_LENGTH);
        if (strlen($value) <= self::MIN_CUT_LENGTH) {
            return $text;
        }
        for ($offset = 0; ($position = strpos($text, $start, $offset)) !== false; $offset = $position + 1) {
            $found = strspn(substr($text, $position, strlen($value)) ^ $value, "\0");
            if (preg_match(self::CUT_OFF, substr($text, $position + $found, 12))) {
                $text = substr($text, 0, $position) . $mask . substr($text, $position + $found);
            }
        }
        return $text;
    }
}
