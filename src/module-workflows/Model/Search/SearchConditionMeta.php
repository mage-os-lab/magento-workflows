<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\NameList;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Variable\ReadableValue;

/**
 * The condition builder's menus for a "Get data" step, in the shape of
 * ConditionMetaProvider. Offers only what the database can filter by.
 *
 * The "entity" is the code of the action, e.g. "data.find_orders".
 */
class SearchConditionMeta
{
    public function __construct(
        private readonly ActionPool $actionPool
    ) {
    }

    public function getSource(string $entity): ?RecordSource
    {
        $action = $this->actionPool->has($entity) ? $this->actionPool->get($entity) : null;
        return $action instanceof FindRecords ? $action->getSource() : null;
    }

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when there is no such node type
     */
    public function getMetaForNode(RecordSource $source, string $nodeType): array
    {
        if (!in_array($nodeType, [ConditionSql::TYPE_GROUP, ConditionSql::TYPE_FIELD], true)) {
            throw new \InvalidArgumentException(sprintf('There is no condition type "%s" for a search', $nodeType));
        }
        $isGroup = $nodeType === ConditionSql::TYPE_GROUP;
        return [
            'type' => $nodeType,
            'kind' => $isGroup ? ConditionMetaProvider::KIND_COMBINE : ConditionMetaProvider::KIND_LEAF,
            'label' => $isGroup ? (string) __('Conditions') : $source->getLabel(),
            'new_children' => $isGroup ? $this->getMenu($source) : [],
            'attributes' => $isGroup ? [] : $this->getAttributes($source),
            'relations' => [],
            'aggregators' => $isGroup ? $this->toOptions(['all' => __('ALL'), 'any' => __('ANY')]) : [],
            'value_options' => [],
            'match_modes' => [],
            'input_type' => $isGroup ? null : 'string',
            'value_element' => $isGroup ? null : 'text',
            'operators' => [],
            'compares_variable' => false,
            'operators_without_value' => $isGroup ? [] : [Operators::IS_EMPTY, Operators::NOT_EMPTY],
        ];
    }

    /**
     * @return array<int, array{label: string, options: array<int, array{value: string, label: string}>}>
     */
    private function getMenu(RecordSource $source): array
    {
        $fields = [];
        foreach ($this->getSearchFields($source) as $code => $field) {
            $fields[] = ['value' => ConditionSql::TYPE_FIELD . '|' . $code, 'label' => $field->label];
        }
        return [
            ['label' => $source->getLabel(), 'options' => $fields],
            ['label' => (string) __('More conditions'), 'options' => [
                ['value' => ConditionSql::TYPE_GROUP, 'label' => (string) __('Group of conditions')],
            ]],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getAttributes(RecordSource $source): array
    {
        $attributes = [];
        $fields = $this->getSearchFields($source);
        // The discount of a price rule can be 10%
        $hasAmounts = !isset($fields['simple_action']);
        foreach ($fields as $code => $field) {
            [$inputType, $valueElement] = match ($field->type) {
                Field::NUMBER => ['numeric', 'text'],
                Field::DATE, Field::DAY => ['date', 'date'],
                Field::SELECT => ['select', 'select'],
                Field::BOOLEAN => ['boolean', 'select'],
                Field::LIST => ['multiselect', 'multiselect'],
                Field::NAMES => [NameList::INPUT_TYPE, 'text'],
                default => ['string', 'text'],
            };
            $labels = Operators::getLabels($inputType);
            $attributes[$code] = [
                'label' => $field->label,
                'input_type' => $inputType,
                'value_element' => $valueElement,
                'operators' => array_map(static fn (string $operator): array => [
                    'value' => $operator,
                    'label' => (string) $labels[$operator],
                ], $field->getOperators()),
                'value_options' => $field->type === Field::BOOLEAN
                    ? $this->toOptions(['1' => __('Yes'), '0' => __('No')])
                    : ConditionMetaProvider::flattenOptions($field->getOptions()),
            ];
            if ($hasAmounts && $field->type === Field::NUMBER && ReadableValue::isMoneyName($code)) {
                $attributes[$code]['kind'] = ReadableValue::MONEY;
            }
        }
        return $attributes;
    }

    /**
     * @return array<string, Field>
     */
    private function getSearchFields(RecordSource $source): array
    {
        return array_filter($source->getFields(), static fn (Field $field): bool => $field->isInSearch);
    }

    /**
     * @param array<int|string, mixed> $labels
     * @return array<int, array{value: string, label: string}>
     */
    private function toOptions(array $labels): array
    {
        return array_map(
            static fn (int|string $value, mixed $label): array => [
                'value' => (string) $value,
                'label' => (string) $label,
            ],
            array_keys($labels),
            $labels
        );
    }
}
