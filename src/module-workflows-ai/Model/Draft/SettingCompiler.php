<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Option\OptionSourcePool;

/**
 * Turns one setting as the AI writes it into the value the step stores.
 */
class SettingCompiler
{
    private const DURATION = '/^P(?=\d|T\d)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(\d+H)?(\d+M)?(\d+S)?)?$/';

    public function __construct(
        private readonly ConditionCompiler $conditions,
        private readonly OptionSourcePool $optionSources
    ) {
    }

    /**
     * @param array<string, mixed> $field of the config form
     * @param string[] $problems what the AI has to correct
     * @param string[] $openPoints what only the merchant can do
     * @return string|bool|null null when it stays empty
     */
    public function compile(array $field, mixed $value, array &$problems, array &$openPoints): string|bool|null
    {
        $name = (string) $field['name'];
        if ($field['type'] === 'conditions') {
            return $this->conditions->compile($value, (string) $field['entity'], $problems);
        }
        if ($field['type'] === 'boolean') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        if (is_array($value)) {
            $value = implode(',', array_filter($value, 'is_scalar'));
        }
        if (!is_scalar($value)) {
            $problems[] = sprintf('The setting "%s" has to be a text.', $name);
            return null;
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $isMultiple = $field['type'] === 'multiselect';
        if (isset($field['options_search'])) {
            return $this->lookUp($field, $isMultiple ? explode(',', $value) : [$value], $openPoints);
        }
        if (!empty($field['options'])) {
            $options = array_column($field['options'], 'label', 'value');
            $found = array_map(
                static fn (string $one): ?string => self::findOption($options, trim($one)),
                $isMultiple ? explode(',', $value) : [$value]
            );
            if (in_array(null, $found, true)) {
                $problems[] = sprintf(
                    '"%s" is no value for "%s". Possible: %s.',
                    $value,
                    $name,
                    implode(', ', array_keys($options))
                );
                return null;
            }
            return implode(',', $found);
        }
        $isPlaceholder = str_contains($value, '{{');
        $problem = match (true) {
            in_array($field['type'], ['number', 'integer'], true) && !is_numeric($value) && !$isPlaceholder
                => 'has to be a number',
            $field['type'] === 'duration' && !preg_match(self::DURATION, $value)
                => 'has to be a duration such as PT2H, P3D or P1W',
            default => null,
        };
        if ($problem !== null) {
            $problems[] = sprintf('The setting "%s" %s.', $name, $problem);
            return null;
        }
        return $field['type'] === 'variable' ? trim($value, '{} ') : $value;
    }

    /**
     * The AI only knows the name of a customer group or a channel. When
     * nothing fits clearly, the merchant chooses.
     *
     * @param array<string, mixed> $field
     * @param string[] $names
     * @param string[] $openPoints
     */
    private function lookUp(array $field, array $names, array &$openPoints): ?string
    {
        $code = (string) $field['options_search']['source'];
        $source = $this->optionSources->has($code) ? $this->optionSources->get($code) : null;
        $found = [];
        foreach (array_filter(array_map('trim', $names)) as $name) {
            if (str_contains($name, '{{')) {
                $found[] = $name;
                continue;
            }
            // An entry without a value is only a hint
            $options = array_filter(
                array_column($source?->fetch($name) ?? [], 'label', 'value'),
                static fn (int|string $value): bool => $value !== '',
                ARRAY_FILTER_USE_KEY
            );
            $match = self::findOption($options, $name) ?? (count($options) === 1 ? (string) key($options) : null);
            if ($match === null) {
                $openPoints[] = (string) __('Choose "%1": nothing is clearly called "%2".', $field['label'], $name);
                return null;
            }
            $found[] = $match;
        }
        return implode(',', $found) ?: null;
    }

    /**
     * @param array<array-key, string> $options label by value
     */
    private static function findOption(array $options, string $text): ?string
    {
        $text = mb_strtolower($text);
        foreach ($options as $value => $label) {
            if ($text === mb_strtolower((string) $value) || $text === mb_strtolower(trim($label, '# '))) {
                return (string) $value;
            }
        }
        return null;
    }
}
