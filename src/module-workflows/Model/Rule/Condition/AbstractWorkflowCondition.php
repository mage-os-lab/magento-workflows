<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\AbstractCondition;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\NameList;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\ReadableValue;

/**
 * Base of the conditions on a field of a record.
 *
 * The data the workflow started with is checked first. Only for a field that
 * isn't in there the record is loaded (docs/06-conditions.md).
 *
 * Dates are compared by day, in the time zone of the shop. A value like "-30 days"
 * is stored as it is and counts from the day the condition is checked:
 *
 *  created_at <= "-30 days"  created at least 30 days ago
 *  created_at >= "-30 days"  created within the last 30 days
 */
abstract class AbstractWorkflowCondition extends AbstractCondition
{
    /**
     * Model-local memoization key for the hydrated entity (false = miss)
     */
    private const KEY_HYDRATED = '__hydrated_entity';

    /** Names for the report: what is checked, and what it is compared with if that isn't a fixed value */
    public const KEY_FIELD_NAME = 'name_of_field';
    public const KEY_VALUE_NAME = 'name_of_value';

    /** Input types whose comparisons have words of their own, see Operators::getLabels() */
    private const OWN_WORDS = [NameList::INPUT_TYPE, 'date'];

    /**
     * Relative date VALUE expressions resolved at evaluation time
     */
    private const RELATIVE_DATE_PATTERN = '/^[+-]\s*\d+\s+(minute|hour|day|week|month|year)s?$/i';

    /**
     * What the record had, once per checked value (order items: once per item)
     *
     * @var array<int, mixed>
     */
    private array $foundValues = [];

    private string $foundNote = '';

    private bool $matched = false;

    /**
     * @param array<string, mixed> $arr
     * @return $this
     */
    public function loadArray($arr)
    {
        foreach ([self::KEY_FIELD_NAME, self::KEY_VALUE_NAME] as $key) {
            $this->setData($key, $arr[$key] ?? null);
        }

        return parent::loadArray($arr);
    }

    /**
     * Two-phase validation: snapshot first, hydrate on miss.
     *
     * Parameter is widened from the core AbstractModel to DataObject because
     * workflow snapshots are plain DataObjects, not ORM models.
     *
     * @param DataObject $model
     */
    public function validate(DataObject $model): bool
    {
        $attribute = (string)$this->getAttribute();
        if ($attribute === '') {
            return false;
        }
        // The value would show up in the run and in test results
        if (in_array($attribute, TriggerPayload::SENSITIVE_KEYS, true)) {
            return (bool)$this->validateAttribute(null);
        }
        if ($model->hasData($attribute)) {
            return (bool)$this->validateAttribute($model->getData($attribute));
        }
        $entity = $this->hydrateEntity($model);
        if ($entity !== null) {
            return (bool)$this->validateAttribute($entity->getData($attribute));
        }
        return (bool)$this->validateAttribute(null);
    }

    /**
     * @param mixed $validatedValue
     * @return bool
     */
    public function validateAttribute($validatedValue)
    {
        return $this->setChecked($validatedValue, $this->compare($validatedValue));
    }

    /**
     * Remember for the merchant what this condition found
     */
    protected function setChecked(mixed $found, bool $matched): bool
    {
        $this->foundValues[] = $found;

        return $this->matched = $matched;
    }

    public function wasChecked(): bool
    {
        return $this->foundValues !== [];
    }

    /**
     * @return array<int, mixed>
     */
    public function getFoundValues(): array
    {
        return $this->foundValues;
    }

    /**
     * What the merchant should know about the value that was found
     */
    public function getFoundNote(): string
    {
        return $this->foundNote;
    }

    protected function setFoundNote(string $note): void
    {
        $this->foundNote = $note;
    }

    /**
     * What the record was compared with
     */
    public function getExpected(): mixed
    {
        return $this->getData('value');
    }

    public function isMatched(): bool
    {
        return $this->matched;
    }

    /**
     * A sentence for a field whose name doesn't say it all
     */
    public function getFieldHelp(): string
    {
        return '';
    }

    public function isMoney(): bool
    {
        return $this->getInputType() === 'numeric' && ReadableValue::isMoneyName((string) $this->getAttribute());
    }

    /**
     * @return array<string, string[]>
     */
    public function getDefaultOperatorInputByType()
    {
        return Operators::getByInputType() + parent::getDefaultOperatorInputByType();
    }

    /**
     * @return array<string, \Magento\Framework\Phrase>
     */
    public function getDefaultOperatorOptions()
    {
        return Operators::getLabels() + parent::getDefaultOperatorOptions();
    }

    /**
     * @return array<int, array{value: string, label: mixed}>
     */
    public function getOperatorSelectOptions()
    {
        $type = $this->getInputType();
        if (!in_array($type, self::OWN_WORDS, true)) {
            return parent::getOperatorSelectOptions();
        }
        $words = Operators::getWords($type, Operators::getByInputType()[$type]);
        return array_map(static fn (string $operator, mixed $label): array => [
            'value' => $operator,
            'label' => $label,
        ], array_keys($words), $words);
    }

    /**
     * @return mixed
     */
    public function getOperatorName()
    {
        $labels = Operators::getLabels((string) $this->getInputType()) + $this->getDefaultOperatorOptions();
        return $labels[$this->getOperator()] ?? '';
    }

    private function compare(mixed $validatedValue): bool
    {
        $operator = (string) $this->getOperator();
        if (!Operators::needsValue($operator)) {
            return (new ValueComparator())->isEmpty($validatedValue) === ($operator !== Operators::NOT_EMPTY);
        }
        // Comparing with nothing never matches, not even "is not"
        if (Operators::isMissing($this->getData('value'))) {
            return false;
        }
        if ($this->hasWrongValue()) {
            $this->setFoundNote((string) __('but "%1" is no number', $this->getData('value')));
            return false;
        }
        if ($this->getInputType() === NameList::INPUT_TYPE) {
            return NameList::matches($validatedValue, $operator, $this->getData('value'));
        }
        if ($validatedValue === null) {
            return in_array($this->getOperator(), ['!=', '!{}', '!()'], true);
        }
        if (is_bool($validatedValue)) {
            // Core compares texts, and false would be an empty one
            $validatedValue = $validatedValue ? '1' : '0';
        }
        if (in_array($operator, ['()', '!()'], true)) {
            // Magento doesn't take a single 0 for a list, which is the group of guests
            $value = $this->getData('value');
            $this->setValueParsed(is_array($value)
                ? $value
                : preg_split('#\s*[,;]\s*#', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY));
        }
        if ($this->getInputType() === 'date') {
            $this->setValueParsed($this->toDay($this->getData('value')));
            $validatedValue = $this->toDay($validatedValue);
        }

        return (bool)parent::validateAttribute($validatedValue);
    }

    /**
     * A text where a number belongs, such as "1.000,50". Such a condition never matches.
     */
    public function hasWrongValue(): bool
    {
        $value = $this->getData('value');

        return $this->getInputType() === 'numeric' && is_string($value) && !is_numeric($value)
            && in_array($this->getOperator(), ['==', '!=', '>', '<', '>=', '<='], true)
            && !Operators::isMissing($value);
    }

    /**
     * Relative date VALUES must survive save-time serialization verbatim:
     * core asArray()/getValueParsed() flow through getValue(), whose date
     * branch would freeze '-30 days' to a concrete Y-m-d via setValue() +
     * setIsValueParsed(true). Return the raw expression instead — resolution
     * happens in validateAttribute() at evaluation time. Absolute values
     * fall through to the untouched core behavior.
     *
     * @return mixed
     */
    public function getValue()
    {
        if ($this->getInputType() === 'date'
            && !$this->getIsValueParsed()
            && $this->isRelativeDateValue($this->getData('value'))
        ) {
            return $this->getData('value');
        }
        return parent::getValue();
    }

    private function isRelativeDateValue(mixed $value): bool
    {
        return is_string($value) && preg_match(self::RELATIVE_DATE_PATTERN, trim($value)) === 1;
    }

    /**
     * "-30 days" as the day it stands for now. Anything else stays as it is.
     */
    public function readRelativeDate(mixed $value): mixed
    {
        return $this->isRelativeDateValue($value) ? $this->toDay($value) : $value;
    }

    /**
     * The day in the time zone of the shop, without the time. "-30 days" counts from today.
     */
    private function toDay(mixed $date): mixed
    {
        if (!is_scalar($date)) {
            return $date;
        }
        try {
            return $this->getShopFormat()
                ->parseDate((string) preg_replace('/^([+-])\s+/', '$1', trim((string) $date)))
                ->format('Y-m-d');
        } catch (\Exception) {
            return $date;
        }
    }

    protected function getShopFormat(): ShopFormat
    {
        return new ShopFormat(new \DateTimeZone((string) $this->_localeDate->getConfigTimezone()));
    }

    /**
     * Hydrate the execution entity for phase 2, memoized on the model
     */
    protected function hydrateEntity(DataObject $model): ?DataObject
    {
        if ($model->hasData(self::KEY_HYDRATED)) {
            $memoized = $model->getData(self::KEY_HYDRATED);
            return $memoized instanceof DataObject ? $memoized : null;
        }
        $provider = $model->getData(HydrationProviderInterface::KEY_PROVIDER);
        $entityType = (string)($model->getData(HydrationProviderInterface::KEY_ENTITY_TYPE) ?? '');
        $entityId = (int)($model->getData(HydrationProviderInterface::KEY_ENTITY_ID) ?? 0);
        if (!$provider instanceof HydrationProviderInterface || $entityType === '' || $entityId <= 0) {
            $model->setData(self::KEY_HYDRATED, false);
            return null;
        }
        $entity = $provider->getEntity(
            $entityType,
            $entityId,
            (bool)$model->getData(HydrationProviderInterface::KEY_FRESH)
        );
        $model->setData(self::KEY_HYDRATED, $entity ?? false);
        return $entity;
    }

    /**
     * The choices of a field that another package contributed
     *
     * @param array{options?: \Closure(): array<int|string, mixed>} $metadata see AggregateProviderInterface
     * @return array<int|string, mixed>
     */
    protected function getAggregateOptions(array $metadata): array
    {
        return isset($metadata['options']) ? ($metadata['options'])() : [];
    }
}
