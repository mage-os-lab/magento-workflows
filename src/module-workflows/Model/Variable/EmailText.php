<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

/**
 * The text of an email as HTML and back
 */
class EmailText
{
    /** Up to a character that ends an address, or the escaped form of one */
    private const ADDRESS = '~\bhttps?://(?:(?!&(?:lt|gt|quot|\#0?39);)[^\s<>"\'])+(?<![.,;:!?)\]])~i';

    /**
     * @param bool $isHtml from a filter that escaped everything itself, such as "table"
     */
    public static function escapeValue(string $text, bool $isHtml = false): string
    {
        return $isHtml ? $text : nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * @param string $address
     * @param string $name what the picture shows, for whoever doesn't see it
     * @param int $width in pixels, for mail programs that ignore styles
     * @return string HTML
     */
    public static function writePicture(string $address, string $name, int $width): string
    {
        return sprintf(
            '<img src="%s" alt="%s" width="%d" style="display:block;border:0;height:auto;max-width:100%%">',
            self::escapeValue($address),
            htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $width
        );
    }

    /**
     * Addresses become links, and a table needs no line break behind it
     *
     * @param string $html escaped text with the tags from "table" and "button"
     */
    public static function finish(string $html): string
    {
        $html = (string) preg_replace('~</table>\s*<br />~', '</table>', $html);
        $isInLink = false;
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($parts as $index => $part) {
            if (str_starts_with($part, '<')) {
                $isInLink = str_starts_with($part, '<a ') || ($isInLink && $part !== '</a>');
            } elseif (!$isInLink && str_contains($part, '://')) {
                $parts[$index] = (string) preg_replace(self::ADDRESS, '<a href="$0">$0</a>', $part);
            }
        }
        return implode('', $parts);
    }

    /**
     * How it reads in a run or a test
     */
    public static function toPlainText(string $html): string
    {
        $text = (string) preg_replace_callback(
            '~<a href="([^"]*)"[^>]*>(.*?)</a>~s',
            static fn (array $match): string => $match[1] === $match[2] ? $match[2] : $match[2] . ': ' . $match[1],
            $html
        );
        $text = (string) preg_replace('~<img [^>]*>~', '[' . __('Picture') . ']', $text);
        $text = strtr(
            (string) preg_replace(
                ['~</tr></table>\n?~', '~<br />\n?~', '~</t[dh]>(?=<t)~'],
                ["\n", "\n", ' | '],
                $text
            ),
            ['</tr>' => "\n"]
        );
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
