<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\Duration;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\PlainLanguageRenderer;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Variable\ReadableConfig;
use MageOS\Workflows\Model\Variable\ValueNames;

/**
 * Old and new values of what changed between two versions, as people know them: "Quantity: -5 to 9".
 * What has no short text, such as a list of details to ask for, is left out.
 */
class ChangedValues
{
    /** Of a long text, only the part that differs is shown */
    private const TEXT_LENGTH = 100;
    private const TEXT_BEFORE = 30;

    /** @var array<string, array<string, string>> option source => labels */
    private array $optionLabels = [];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly StepNames $stepNames,
        private readonly OptionSourcePool $optionSources,
        private readonly ConditionMetaProvider $conditions,
        private readonly PlainLanguageRenderer $renderer,
        private readonly ValueNames $valueNames,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * What starts the workflow, with the settings of the start
     *
     * @param array<string, mixed> $before see WorkflowFields
     * @param array<string, mixed> $after
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function ofStart(array $before, array $after): array
    {
        $describe = fn (array $fields): string => $this->renderer->describeStart(
            $fields['trigger_type'],
            $fields['trigger_ref'],
            $fields['entity_type']
        );
        $values = $this->pair((string) __('What starts it'), $describe($before), $describe($after));
        [$old, $new] = array_map(
            static fn (array $fields): array =>
                (array) (json_decode($fields['definition'], true)['trigger_config'] ?? []),
            [$before, $after]
        );
        foreach (array_keys($new + $old) as $name) {
            $values = [...$values, ...$this->pair(
                ValueNames::humanize((string) $name),
                $this->toText($old[$name] ?? null, []),
                $this->toText($new[$name] ?? null, [])
            )];
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $before see WorkflowFields
     * @param array<string, mixed> $after
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function ofSettings(array $before, array $after): array
    {
        $websites = function (array $ids): string {
            $names = [];
            foreach ($this->storeManager->getWebsites() as $id => $website) {
                if (in_array((int) $id, $ids, true)) {
                    $names[] = (string) $website->getName();
                }
            }
            return $ids === [] ? (string) __('All websites') : implode(', ', $names);
        };
        return [
            ...$this->pair((string) __('Name'), $before['name'], $after['name']),
            ...($before['website_ids'] === $after['website_ids'] ? [] : $this->pair(
                (string) __('Websites'),
                $websites($before['website_ids']),
                $websites($after['website_ids'])
            )),
        ];
    }

    /**
     * One setting of a step
     *
     * @param array<string, mixed> $step
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function ofSetting(array $step, string $name, mixed $old, mixed $new, string $entityType): array
    {
        $code = $step['action'] ?? null;
        $action = is_string($code) && $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        $type = $action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes()[$name] ?? null : null;
        $label = $this->stepNames->getFieldName($step, $name);
        if ($type === ConfigFieldTypesInterface::CONDITIONS) {
            return []; // a search has fields of its own, the name of the setting has to do
        }
        $form = $action instanceof ActionMetadataInterface ? $action->getConfigForm() : [];
        $field = array_column($form, null, 'name')[$name] ?? [];
        if (($step['type'] ?? null) !== Definition::STEP_ACTION && in_array($name, ['duration', 'timeout'], true)) {
            $field['type'] = 'duration';
        }
        // The editor doesn't store a default nobody touched
        [$old, $new] = [$old ?? $field['default'] ?? null, $new ?? $field['default'] ?? null];
        $texts = array_map(
            fn (mixed $value): string => $this->toText(
                ReadableConfig::from($action, [$name => $value])[$name],
                $field,
                $entityType
            ),
            [$old, $new]
        );
        return $this->pair($label, ...self::cut(...$texts));
    }

    /**
     * Single conditions that are only in one of the two
     *
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function ofConditions(string $label, mixed $old, mixed $new, string $entityType): array
    {
        [$old, $new] = [$this->getLines($old, $entityType), $this->getLines($new, $entityType)];
        $values = [];
        foreach ($new as $index => $line) {
            // The same line in both versions says nothing
            $same = array_search($line, $old, true);
            if ($same !== false) {
                unset($new[$index], $old[$same]);
            }
        }
        foreach ($old as $line) {
            // "Order Total is more than 1000" belongs to "Order Total is more than 1500"
            $match = array_search($line['field'], array_column($new, 'field'), true);
            $partner = $match === false ? null : array_splice($new, (int) $match, 1)[0];
            $values[] = ['field' => $label, 'from' => $line['text'], 'to' => $partner['text'] ?? ''];
        }
        foreach ($new as $line) {
            $values[] = ['field' => $label, 'from' => '', 'to' => $line['text']];
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $old a switch
     * @param array<string, mixed> $new
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function ofPaths(array $old, array $new, string $entityType): array
    {
        $paths = static fn (array $step): array => array_column(
            array_filter((array) ($step['cases'] ?? []), 'is_array'),
            null,
            'key'
        );
        [$oldPaths, $newPaths] = [$paths($old), $paths($new)];
        $values = [];
        foreach (array_keys($newPaths + $oldPaths) as $key) {
            $from = isset($oldPaths[$key]) ? StepNames::getPathName($old, (string) $key) : '';
            $to = isset($newPaths[$key]) ? StepNames::getPathName($new, (string) $key) : '';
            $values = [...$values, ...$this->pair((string) __('Paths'), $from, $to)];
            if ($from !== '' && $to !== '') {
                $values = [...$values, ...$this->ofConditions(
                    (string) __('Path "%1"', $to),
                    $oldPaths[$key]['conditions_serialized'] ?? null,
                    $newPaths[$key]['conditions_serialized'] ?? null,
                    $entityType
                )];
            }
        }
        return $values;
    }

    /**
     * @return array<int, array{field: string, from: string, to: string}>
     */
    public function pair(string $label, string $from, string $to): array
    {
        return $from === $to ? [] : [['field' => $label, 'from' => $from, 'to' => $to]];
    }

    /**
     * @return array<int, array{field: string, text: string}> one entry per condition, whatever group it is in
     */
    private function getLines(mixed $tree, string $entityType): array
    {
        $tree = is_string($tree) ? json_decode($tree, true) : $tree;
        if (!is_array($tree)) {
            return [];
        }
        if (isset($tree['conditions']) || !isset($tree['attribute'])) {
            return array_merge([], ...array_map(
                fn (mixed $node): array => $this->getLines($node, $entityType),
                array_values((array) ($tree['conditions'] ?? []))
            ));
        }
        try {
            $words = $this->conditions->describe($entityType, $tree);
        } catch (\InvalidArgumentException) {
            $words = null; // the extension with this condition is gone
        }
        $value = $tree['value'] ?? '';
        if (!Operators::needsValue((string) ($tree['operator'] ?? ''))) {
            $value = '';
        }
        $labels = array_combine($words['choices'] ?? [], $words['choice_labels'] ?? []);
        $value = implode(', ', array_map(
            fn (mixed $single): string => $labels[(string) $single] ?? $this->nameValues((string) $single, $entityType),
            array_filter(is_array($value) ? $value : [$value], 'is_scalar')
        ));
        return [[
            'field' => ($tree['type'] ?? '') . ' ' . $tree['attribute'],
            'text' => trim(($words['label'] ?? ValueNames::humanize((string) $tree['attribute'])) . ' ' . $value),
        ]];
    }

    /**
     * @param array<string, mixed> $field of a form, empty when nobody described it
     */
    private function toText(mixed $value, array $field, string $entityType = ''): string
    {
        $type = $field['type'] ?? '';
        if (is_bool($value) || $type === 'boolean') {
            return (string) (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? __('Yes') : __('No'));
        }
        if (is_array($value)) {
            $texts = array_filter($value, 'is_scalar');

            return array_is_list($value) && count($texts) === count($value)
                ? implode(', ', array_map(fn (mixed $one): string => $this->toText($one, $field, $entityType), $texts))
                : '';
        }
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if ($type === 'duration') {
            return Duration::toText($value);
        }
        $labels = $this->getOptionLabels($field);

        return $labels[$value] ?? $this->nameValues($value, $entityType);
    }

    /**
     * "{{ trigger.increment_id }}" is "[Order number]" in the editor
     */
    private function nameValues(string $text, string $entityType): string
    {
        return (string) preg_replace_callback(
            '/\{\{-?\s*([\w.\-\[\]]+)[^{}]*\}\}/',
            fn (array $match): string => '[' . $this->valueNames->get($match[1], $entityType) . ']',
            $text
        );
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function getOptionLabels(array $field): array
    {
        if (!empty($field['options'])) {
            return array_map('strval', array_column($field['options'], 'label', 'value'));
        }
        $source = (string) ($field['options_search']['source'] ?? '');
        if ($source === '' || !$this->optionSources->has($source)) {
            return [];
        }
        return $this->optionLabels[$source] ??= array_map(
            'strval',
            array_column($this->optionSources->get($source)->all(), 'label', 'value')
        );
    }

    /**
     * The part of two long texts where they differ
     *
     * @return array{string, string}
     */
    private static function cut(string $from, string $to): array
    {
        $from = trim((string) preg_replace('/\s+/u', ' ', $from));
        $to = trim((string) preg_replace('/\s+/u', ' ', $to));
        if (max(mb_strlen($from), mb_strlen($to)) <= self::TEXT_LENGTH) {
            return [$from, $to];
        }
        $same = 0;
        [$fromChars, $toChars] = [mb_str_split($from), mb_str_split($to)];
        while (isset($fromChars[$same], $toChars[$same]) && $fromChars[$same] === $toChars[$same]) {
            $same++;
        }
        $start = max(0, $same - self::TEXT_BEFORE);
        $part = static fn (string $text): string => $text === '' ? '' : ($start > 0 ? '…' : '')
            . mb_substr($text, $start, self::TEXT_LENGTH)
            . (mb_strlen($text) > $start + self::TEXT_LENGTH ? '…' : '');

        return [$part($from), $part($to)];
    }
}
