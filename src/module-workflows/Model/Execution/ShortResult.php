<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

/**
 * What the page of a run shows of a long result, once no step needs it any more.
 */
class ShortResult
{
    /** Shorter results stay as they are */
    public const MIN_LENGTH = 2000;

    /** The page prints ten lines of a list: nine entries and how many more there were */
    private const LIST_LENGTH = 9;
    private const TEXT_LENGTH = 200;
    private const MAX_LENGTH = 10000;

    /**
     * @param array<int|string, mixed> $output what an action returned
     * @return array<int|string, mixed>
     */
    public function get(array $output): array
    {
        $short = $this->shorten($output);
        // An answer with hundreds of fields: only the single values
        return strlen((string) json_encode($short)) > self::MAX_LENGTH ? $this->getSingleValues($short) : $short;
    }

    /**
     * Even less, for what the page doesn't show: how many there were, but none of them
     *
     * @param array<int|string, mixed> $output
     * @return array<int|string, mixed>
     */
    public function getSingleValues(array $output): array
    {
        return $this->shorten(array_slice(array_filter($output, 'is_scalar'), 0, self::LIST_LENGTH));
    }

    private function shorten(mixed $value): mixed
    {
        if (is_string($value) && mb_strlen($value) > self::TEXT_LENGTH) {
            // Without the last word: half an email address wouldn't be found when a customer is erased
            return preg_replace('/\S*$/u', '', mb_substr($value, 0, self::TEXT_LENGTH)) . '…';
        }
        if (!is_array($value)) {
            return $value;
        }
        $more = count($value) - self::LIST_LENGTH;
        if (array_is_list($value) && $more > 1) {
            $value = [...array_slice($value, 0, self::LIST_LENGTH), (string) __('and %1 more', $more)];
        }
        return array_map([$this, 'shorten'], $value);
    }
}
