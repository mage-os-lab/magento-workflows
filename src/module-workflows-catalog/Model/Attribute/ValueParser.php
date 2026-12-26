<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Attribute;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\Exception\LocalizedException;

/**
 * Turns the text a merchant entered into what the attribute stores, or says
 * why it can't. Magento itself doesn't check: a price of "twelve" becomes 0.
 */
class ValueParser
{
    private const YES = ['1', 'yes', 'true', 'on'];
    private const NO = ['0', 'no', 'false', 'off'];
    private const MAX_VARCHAR = 255;
    /** The database cuts bigger numbers off without a word */
    private const MAX_WHOLE = 2147483647;
    private const MAX_DECIMAL = 99999999.99;

    public function __construct(
        private readonly DateParser $dateParser
    ) {
    }

    /**
     * @throws LocalizedException
     */
    public function parse(Attribute $attribute, string $value, int $storeId): string|int|float
    {
        $value = trim($value);
        $input = (string)$attribute->getFrontendInput();
        $type = (string)$attribute->getBackendType();
        if ($input === 'boolean') {
            return $this->parseBoolean($attribute, $value);
        }
        if ($input === 'multiselect') {
            return $this->parseOptions($attribute, $value);
        }
        if ($input === 'select' && $attribute->usesSource()) {
            return $this->parseOption($attribute, $value);
        }
        if ($type === 'decimal' || $type === 'int') {
            return $this->parseNumber($attribute, $value, $type === 'int');
        }
        if ($type === 'datetime') {
            return $this->dateParser->parse($value, $storeId, $input === 'datetime' ? 'Y-m-d H:i:s' : 'Y-m-d');
        }
        if ($type === 'varchar' && mb_strlen($value) > self::MAX_VARCHAR) {
            throw new LocalizedException(
                __('The value for "%1" is too long. It can have %2 characters.', $this->label($attribute), 255)
            );
        }
        return $value;
    }

    /**
     * The stored value as a merchant would write it: names instead of option IDs
     */
    public function format(Attribute $attribute, mixed $stored): string
    {
        if (!is_scalar($stored) || (string)$stored === '') {
            return '';
        }
        $input = $attribute->getFrontendInput();
        if ($input === 'boolean') {
            return (string)($stored ? __('Yes') : __('No'));
        }
        if ($input !== 'multiselect' && !($input === 'select' && $attribute->usesSource())) {
            return (string)$stored;
        }
        $names = array_column(array_reverse($this->options($attribute)), 1, 0);
        return implode(', ', array_map(
            static fn (string $id): string => $names[$id] ?? $id,
            explode(',', (string)$stored)
        ));
    }

    private function parseBoolean(Attribute $attribute, string $value): int
    {
        $lower = mb_strtolower($value);
        if (in_array($lower, self::YES, true) || $lower === mb_strtolower((string)__('Yes'))) {
            return 1;
        }
        if (in_array($lower, self::NO, true) || $lower === mb_strtolower((string)__('No'))) {
            return 0;
        }
        throw new LocalizedException(__('"%1" is Yes or No, not "%2".', $this->label($attribute), $value));
    }

    private function parseNumber(Attribute $attribute, string $value, bool $whole): int|float
    {
        if (!is_numeric($value) || ($whole && (string)(int)$value !== $value)) {
            throw new LocalizedException(__(
                '"%1" needs a number like %2, not "%3".',
                $this->label($attribute),
                $whole ? '12' : '12.50',
                $value
            ));
        }
        if ((float)$value < 0 && in_array($attribute->getFrontendInput(), ['price', 'weight'], true)) {
            throw new LocalizedException(__('"%1" can\'t be negative.', $this->label($attribute)));
        }
        if (abs((float)$value) > ($whole ? self::MAX_WHOLE : self::MAX_DECIMAL)) {
            throw new LocalizedException(__('The number for "%1" is too big: %2.', $this->label($attribute), $value));
        }
        return $whole ? (int)$value : (float)$value;
    }

    private function parseOptions(Attribute $attribute, string $value): string
    {
        $options = $this->options($attribute);
        $ids = [];
        // The whole text first: option names can contain commas
        foreach ($this->find($options, $value) !== null ? [$value] : explode(',', $value) as $piece) {
            if (trim($piece) !== '') {
                $ids[] = $this->find($options, trim($piece)) ?? $this->failUnknown($attribute, $options, $piece);
            }
        }
        return implode(',', array_unique($ids));
    }

    private function parseOption(Attribute $attribute, string $value): string
    {
        $options = $this->options($attribute);
        return $this->find($options, $value) ?? $this->failUnknown($attribute, $options, $value);
    }

    /**
     * Names win over IDs: a size "36" is the size, not the option with the ID 36
     *
     * @param array<int, array{0: string, 1: string}> $options
     */
    private function find(array $options, string $value): ?string
    {
        foreach ($options as [$id, $label]) {
            if (mb_strtolower($label) === mb_strtolower($value)) {
                return $id;
            }
        }
        return in_array($value, array_column($options, 0), true) ? $value : null;
    }

    /**
     * @return array<int, array{0: string, 1: string}> [option ID, name] pairs
     */
    private function options(Attribute $attribute): array
    {
        $source = $attribute->getSource();
        $lists = [$source->getAllOptions()];
        if ($source instanceof Table) {
            // the names shown in the admin, whatever store view this runs in
            $lists[] = $source->getAllOptions(false, true);
        }
        $options = [];
        foreach (array_merge(...$lists) as $option) {
            foreach (is_array($option['value'] ?? null) ? $option['value'] : [$option] as $entry) {
                if ((string)($entry['value'] ?? '') !== '') {
                    $options[] = [(string)$entry['value'], trim((string)$entry['label'])];
                }
            }
        }
        return $options;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $options
     * @throws LocalizedException
     */
    private function failUnknown(Attribute $attribute, array $options, string $value): never
    {
        $names = array_unique(array_column($options, 1));
        throw new LocalizedException(__(
            '"%1" has no option "%2". Possible: %3.',
            $this->label($attribute),
            trim($value),
            implode(', ', array_slice($names, 0, 10)) . (count($names) > 10 ? ', …' : '')
        ));
    }

    private function label(Attribute $attribute): string
    {
        return (string)$attribute->getDefaultFrontendLabel() ?: (string)$attribute->getAttributeCode();
    }
}
