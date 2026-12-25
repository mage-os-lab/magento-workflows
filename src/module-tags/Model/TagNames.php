<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * The rules for the name of a tag. "VIP" and "vip" are the same tag, "Uber" and "Über" are not.
 */
class TagNames
{
    public const MAX_LENGTH = 60;

    /** Between the tags of a record in one text. A name can't contain a comma. */
    public const SEPARATOR = ', ';

    /**
     * @param array<int|string, mixed> $names as somebody typed them
     * @return array<string, string> key => name, without empty ones and duplicates
     * @throws LocalizedException
     */
    public function clean(array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            if (!is_scalar($name)) {
                throw new LocalizedException(__('A tag has to be a text.'));
            }
            // Line breaks, invisible characters and all kinds of spaces
            $name = preg_replace('/[\p{Cc}\p{Z}\x{200B}\x{FEFF}]+/u', ' ', (string) $name);
            if ($name === null) {
                throw new LocalizedException(__('This tag contains characters that can\'t be stored.'));
            }
            $name = trim((string) (\Normalizer::normalize($name) ?: $name));
            if ($name === '') {
                continue;
            }
            if (str_contains($name, ',')) {
                throw new LocalizedException(__('A tag can\'t contain a comma: "%1"', $name));
            }
            if (mb_strlen($name) > self::MAX_LENGTH) {
                throw new LocalizedException(__(
                    'The tag "%1…" is too long. A tag can have up to %2 characters.',
                    mb_substr($name, 0, 30),
                    self::MAX_LENGTH
                ));
            }
            $clean[$this->getKey($name)] ??= $name;
        }
        return $clean;
    }

    /**
     * The same for tags in one text, separated by commas
     *
     * @return array<string, string>
     * @throws LocalizedException
     */
    public function parse(string $names): array
    {
        return $this->clean(explode(',', $names));
    }

    /**
     * What makes two names the same tag
     */
    public function getKey(string $name): string
    {
        return mb_strtolower($name, 'UTF-8');
    }
}
