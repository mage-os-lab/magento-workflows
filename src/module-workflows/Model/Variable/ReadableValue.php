<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\Workflows\Model\Text\ShopFormat;

/**
 * What a value of the database means to people: "$708.00" for 708.0000,
 * "Germany" for DE, "Check / Money order" for checkmo. What the choices of a
 * field are called comes from the "Get …" steps, which know every field of
 * their records.
 */
class ReadableValue
{
    public const TEXT = 'text';
    public const NUMBER = 'number';
    public const MONEY = 'money';
    /** A day, and a moment */
    public const DATE = 'date';
    public const TIME = 'time';
    public const YES_NO = 'yesno';
    public const CHOICE = 'choice';
    public const COUNTRY = 'country';
    public const LINK = 'link';
    /** The address of one */
    public const PICTURE = 'picture';

    private const MONEY_NAME = '/(^|_)(total|subtotal|price|amount|msrp|cost|fee|balance|revenue|turnover|sales|average'
        . '|discounts?|tax|shipping|paid|due|invoiced|refunded|canceled|captured|avg_order_value|amount_[a-z]+'
        . '|after_refunds(?:_change)?|revenue_change)$/';
    private const NO_MONEY = '/(^|_)(qty|count|percent|weight|rate|points|days|free_shipping)(_|$)/';
    /** Their values can look like a number */
    private const TEXT_NAME = '/(^|_)(sku|name|code|id|ids|number|title|email|telephone|phone|postcode|zip|version)$/';
    private const YES_NO_NAME = '/(^|_)(is|has|can)_/';
    private const COUNTRY_NAME = '/(^|_)country(_id|_code)?$/';
    private const DATE_NAME = '/(^|_)(dob|date)$/';
    private const TIME_NAME = '/_at$/';
    private const LINK_NAME = '/(^|_)(url|link)$/';
    private const PICTURE_NAME = '/(^|_)image_url$/';

    /** Answers of an approval. Their names say nothing about them: an "amount" can be a number of boxes. */
    private const ANSWERS = 'payload';

    private const HTML = '~</(?:p|div|span|li|h[1-6]|strong|em|b|i|a|table|style)>|<(?:br|img)\b[^>]*>~i';

    /** What events put in front of a field of the record */
    private const CHANGE = '/^(from|to|previous|new|old)_/';
    /** The same in every kind of record => a kind of record that knows the choices */
    private const SHARED = [
        'store_id' => 'sales_order',
        'website_id' => 'customer',
        'customer_group_id' => 'sales_order',
        'payment_method' => 'sales_order',
        'shipping_method' => 'sales_order',
    ];
    /** Workflows and the "Get …" steps call them differently */
    private const RECORD_TYPES = ['salesrule' => 'cart_price_rule'];

    /** @var array<string, RecordSource>|null by record type */
    private ?array $sources = null;

    /** @var array<string, array<string, Field>> by record type */
    private array $fields = [];

    /** @var array<int, array<string, string>> by the ID of the field object */
    private array $names = [];

    public function __construct(
        private readonly ActionPool $actionPool
    ) {
    }

    /**
     * @param string $recordType "sales_order", or nothing when it isn't known
     * @param array<array-key, mixed> $record the other values of the record
     * @param string $parent the part of the record the field is in, such as "payment"
     */
    public function getKind(
        mixed $value,
        string $field,
        string $recordType = '',
        array $record = [],
        string $parent = ''
    ): string {
        $field = $parent === self::ANSWERS ? '' : $field;
        $known = $this->getField($field, $recordType, $parent);
        $text = is_scalar($value) ? (string) $value : '';
        if (is_bool($value) || $known?->type === Field::BOOLEAN
            || (preg_match(self::YES_NO_NAME, $field) === 1 && in_array($text, ['', '0', '1'], true))
        ) {
            return self::YES_NO;
        }
        if (preg_match(self::COUNTRY_NAME, $field) === 1) {
            return self::COUNTRY;
        }
        if (preg_match(self::PICTURE_NAME, $field) === 1 && preg_match('#^(https?://|$)#', $text) === 1) {
            return self::PICTURE;
        }
        // Everybody knows USD, and it stands behind amounts
        if ($known !== null && in_array($known->type, [Field::SELECT, Field::LIST], true)
            && !str_contains($field, 'currency')
        ) {
            return self::CHOICE;
        }
        if (preg_match('/^\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)?)?$/', $text) === 1
            && strtotime($text) !== false
        ) {
            return strlen($text) === 10 || str_ends_with($text, ' 00:00:00') || $known?->type === Field::DAY
                ? self::DATE
                : self::TIME;
        }
        if ($text === '' && ($known?->type === Field::DAY || preg_match(self::DATE_NAME, $field) === 1)) {
            return self::DATE;
        }
        if ($text === '' && ($known?->type === Field::DATE || preg_match(self::TIME_NAME, $field) === 1)) {
            return self::TIME;
        }
        if (preg_match(self::LINK_NAME, $field) === 1 && preg_match('#^(https?://|$)#', $text) === 1) {
            return self::LINK;
        }
        if (($text !== '' && !is_numeric($text)) || $known?->type === Field::TEXT
            || preg_match(self::TEXT_NAME, $field) === 1
        ) {
            return self::TEXT;
        }
        if ($this->isMoney($field, $record)) {
            return self::MONEY;
        }
        return $text === '' ? self::TEXT : self::NUMBER;
    }

    /**
     * @param array<array-key, mixed> $record
     * @param string|null $currency for amounts whose record doesn't name one, null = the base currency of the shop
     */
    public function toText(
        mixed $value,
        string $field,
        ShopFormat $shopFormat,
        string $recordType = '',
        array $record = [],
        string $parent = '',
        ?string $currency = null
    ): string {
        if (!is_scalar($value)) {
            return '';
        }
        $kind = $this->getKind($value, $field, $recordType, $record, $parent);
        $text = is_bool($value) ? (string) (int) $value : trim((string) $value);
        if ($text === '') {
            return '';
        }
        return match ($kind) {
            self::YES_NO => (string) (in_array($text, ['1', 'true'], true) ? __('Yes') : __('No')),
            self::COUNTRY => $shopFormat->formatCountry($text),
            self::CHOICE => $this->getName($text, $field, $recordType, $record, $parent),
            self::DATE => $shopFormat->formatDate($shopFormat->parseDate($text), 'medium'),
            self::TIME => $shopFormat->formatDate($shopFormat->parseDate($text), 'date and time'),
            self::MONEY => $shopFormat->formatMoney($text, $this->getCurrency($field, $record) ?? $currency),
            // The database writes 3 as 3.0000
            self::NUMBER => is_float($value) || preg_match('/\.\d{4,}$/', $text) === 1
                ? $shopFormat->formatNumber($text)
                : $text,
            default => $this->readHtml((string) $value),
        };
    }

    /**
     * A description from the editor of the admin, as text
     */
    private function readHtml(string $value): string
    {
        if (preg_match(self::HTML, $value) !== 1) {
            return $value;
        }
        $text = strip_tags((string) preg_replace(
            ['~<(style|script)\b.*?</\1>~is', '~<li\b[^>]*>~i', '~\s*(?:<br\s*/?>|</(?:p|div|li|h[1-6]|tr)>)\s*~i'],
            ['', '- ', "\n"],
            $value
        ));
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * What a value can be: the choices of a field, or Yes and No
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getOptions(string $kind, string $field, string $recordType = '', string $parent = ''): array
    {
        $known = $this->getField($field, $recordType, $parent);

        return match (true) {
            $kind === self::YES_NO => [
                ['value' => '1', 'label' => (string) __('Yes')],
                ['value' => '0', 'label' => (string) __('No')],
            ],
            $known !== null && in_array($kind, [self::CHOICE, self::COUNTRY], true) => array_map(
                static fn (string|int $value, string $label): array => ['value' => (string) $value, 'label' => $label],
                array_keys($this->getNames($known)),
                array_values($this->getNames($known))
            ),
            default => [],
        };
    }

    /**
     * What people call a field of a record
     */
    public function getLabel(string $field, string $recordType = ''): string
    {
        return $this->getFields($recordType)[$field]->label ?? ValueNames::humanize($field);
    }

    /**
     * A name of the choice; one that isn't a choice of the shop any more stays as it is
     *
     * @param array<array-key, mixed> $record
     */
    private function getName(string $value, string $field, string $recordType, array $record, string $parent): string
    {
        // The carrier has written down what the customer chose
        if ($field === 'shipping_method' && is_string($record['shipping_description'] ?? null)
            && $record['shipping_description'] !== ''
        ) {
            return $record['shipping_description'];
        }
        $known = $this->getField($field, $recordType, $parent);
        $names = $known === null ? [] : $this->getNames($known);
        if (isset($names[$value])) {
            return $names[$value];
        }
        $all = array_map('trim', explode(',', $value));
        return array_diff($all, array_keys($names)) === []
            ? implode(', ', array_map(static fn (string $single): string => $names[$single], $all))
            : $value;
    }

    /**
     * @return array<string, string> value => name
     */
    private function getNames(Field $field): array
    {
        return $this->names[spl_object_id($field)] ??= array_filter(
            array_column(ConditionMetaProvider::flattenOptions($field->getOptions()), 'label', 'value'),
            static fn (string $label): bool => $label !== ''
        );
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private function isMoney(string $field, array $record): bool
    {
        // 10 can be 10%, and points have a balance as well
        $isOther = in_array($record['simple_action'] ?? '', ['by_percent', 'buy_x_get_y'], true)
            || array_key_exists('points', $record);

        return !$isOther && self::isMoneyName($field);
    }

    /**
     * Whether a number with this name is an amount
     */
    public static function isMoneyName(string $field): bool
    {
        return preg_match(self::MONEY_NAME, $field) === 1 && preg_match(self::NO_MONEY, $field) !== 1;
    }

    /**
     * @param array<array-key, mixed> $record
     */
    public function getCurrency(string $field, array $record): ?string
    {
        $candidates = str_starts_with($field, 'base_')
            ? ['base_currency_code']
            : ['order_currency_code', 'quote_currency_code', 'store_currency_code', 'currency_code', 'currency'];
        foreach ($candidates as $candidate) {
            if (is_string($record[$candidate] ?? null) && $record[$candidate] !== '') {
                return $record[$candidate];
            }
        }
        return null;
    }

    private function getField(string $field, string $recordType, string $parent): ?Field
    {
        $names = [$field, (string) preg_replace(self::CHANGE, '', $field)];
        if ($parent !== '') {
            $names[] = $parent . '_' . $field;
        }
        $fields = $this->getFields($recordType);
        foreach ($names as $name) {
            if (isset($fields[$name])) {
                return $fields[$name];
            }
        }
        foreach ($names as $name) {
            if (isset(self::SHARED[$name])) {
                return $this->getFields(self::SHARED[$name])[$name] ?? null;
            }
        }
        return null;
    }

    /**
     * @return array<string, Field>
     */
    private function getFields(string $recordType): array
    {
        $recordType = self::RECORD_TYPES[$recordType] ?? $recordType;
        if ($this->sources === null) {
            $this->sources = [];
            foreach ($this->actionPool->getAll() as $action) {
                if ($action instanceof FindRecords) {
                    $this->sources[$action->getSource()->getRecordType()] = $action->getSource();
                }
            }
        }
        $source = $this->sources[$recordType] ?? null;

        return $this->fields[$recordType] ??= $source !== null && $source->isAvailable() ? $source->getFields() : [];
    }
}
