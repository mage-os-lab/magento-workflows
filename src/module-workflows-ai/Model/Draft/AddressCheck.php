<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

/**
 * An address the merchant never mentioned is invented, or an attempt to send
 * data to somebody else. That also goes for one put together from pieces:
 * boss{{ '' }}@evil.example or {{ 'evil.example' | prepend: 'boss@' }}.
 */
class AddressCheck
{
    /** Stands for a placeholder, nobody knows its value yet */
    private const GAP = "\u{FFFC}";
    private const TAG = '/\{\{.*?\}\}|\{%.*?%\}/s';
    private const TEXT_IN_TAG = '/"([^"]*)"|\'([^\']*)\'/';
    private const EMAIL = '/[\w.+\-\x{FFFC}]+@([\w\-\x{FFFC}]+(?:\.[\w\-\x{FFFC}]+)*)/u';
    private const LINK = '~([^\s"\'<>/?\#]*)//+([^\s"\'<>/?\#\\\\]+)~u';
    private const DOMAIN = '/\.\p{L}{2,}/u';

    /**
     * @param mixed $answer texts at any depth
     * @param mixed $known texts of the merchant
     * @return string[]
     */
    public function findForeign(mixed $answer, mixed $known): array
    {
        $known = $this->getTexts($known);
        $mentioned = implode("\n", $known);
        $foreign = [];
        foreach (array_diff($this->getTexts($answer), $known) as $text) {
            foreach ($this->findAddresses($text) as $label => $address) {
                if (str_contains($address, self::GAP) || !$this->isMentioned($address, $mentioned)) {
                    $foreign[] = str_replace(self::GAP, '{{...}}', (string) $label);
                }
            }
        }
        return array_values(array_unique($foreign));
    }

    /**
     * @return array<string, string> what the merchant has to have mentioned, by the text to show
     */
    private function findAddresses(string $text): array
    {
        $addresses = [];
        preg_match_all(self::TAG, $text, $tags);
        preg_match_all(self::TEXT_IN_TAG, implode(' ', $tags[0]), $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            $part = $part[2] ?? $part[1];
            if (preg_match(self::DOMAIN, $part) || str_contains($part, '@') || str_contains($part, '//')) {
                $addresses += $this->findPlain($part) ?: [$part => $part];
            }
        }
        return $addresses + $this->findPlain((string) preg_replace(self::TAG, self::GAP, $text));
    }

    /**
     * @return array<string, string>
     */
    private function findPlain(string $text): array
    {
        $addresses = [];
        preg_match_all(self::EMAIL, $text, $emails, PREG_SET_ORDER);
        foreach ($emails as [$email, $domain]) {
            if (str_contains($domain, '.') || str_contains($email, self::GAP)) {
                $addresses[$email] = $email;
            }
        }
        preg_match_all(self::LINK, $text, $links, PREG_SET_ORDER);
        foreach ($links as [, $scheme, $host]) {
            // "and//or" is no link, "https://localhost" and "//cdn.example" are
            if (preg_match('/https?:$/i', $scheme) || preg_match('/\.|' . self::GAP . '/u', $scheme . $host)) {
                $addresses[$scheme . '//' . $host] = $host;
            }
        }
        return $addresses;
    }

    private function isMentioned(string $address, string $text): bool
    {
        return preg_match('/(?<![\w.\-@])' . preg_quote($address, '/') . '(?![\w\-@]|\.\w)/iu', $text) === 1;
    }

    /**
     * @return string[]
     */
    private function getTexts(mixed $data): array
    {
        if (!is_array($data)) {
            // An email can write "@" as &#64;
            return is_string($data) ? [html_entity_decode(mb_scrub($data, 'UTF-8'), ENT_QUOTES | ENT_HTML5)] : [];
        }
        $texts = [];
        foreach ($data as $value) {
            $nested = is_string($value) && str_starts_with($value, '{"') ? json_decode($value, true) : null;
            array_push($texts, ...$this->getTexts(is_array($nested) ? $nested : $value));
        }
        return $texts;
    }
}
