<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

/**
 * Fills values into JSON text without letting them change its structure. The
 * values are marked while the text is filled and written once their place is known.
 */
class JsonText
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Whether a template is a JSON object or list, not other text or a single placeholder
     */
    public function isJson(string $template): bool
    {
        return (bool)preg_match('/^\s*(\{%.*?%\}\s*)*[{\[](?![{%])/s', $template);
    }

    public function mark(string $value): string
    {
        return "\x02" . base64_encode($value) . "\x03";
    }

    public function finish(string $text): string
    {
        $inString = false;
        return (string)preg_replace_callback(
            '/\x02([^\x03]*)\x03|\\\\.|"/s',
            function (array $match) use (&$inString): string {
                if (isset($match[1])) {
                    $value = (string)base64_decode($match[1], true);
                    return $inString ? substr($this->encode($value), 1, -1) : $this->write($value);
                }
                $inString = $match[0] === '"' ? !$inString : $inString;
                return $match[0];
            },
            $text
        );
    }

    /**
     * A value that stands on its own: numbers, lists and the like stay what they are
     */
    private function write(string $value): string
    {
        if (trim($value) === '') {
            return 'null';
        }
        json_decode($value);
        return json_last_error() === JSON_ERROR_NONE ? $value : $this->encode($value);
    }

    private function encode(string $value): string
    {
        return (string)json_encode($value, self::FLAGS);
    }
}
