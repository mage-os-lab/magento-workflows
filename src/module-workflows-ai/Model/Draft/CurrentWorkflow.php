<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Model\Definition\Definition;

/**
 * The workflow that should change. The AI sees a shortened copy without keys
 * and passwords, and what it doesn't change comes back from here.
 */
class CurrentWorkflow
{
    private const HIDDEN = '[hidden]';
    private const SHORTENED = '[shortened]';
    private const SHOWN_LENGTH = 1500;

    /** @var array<string, mixed> */
    private readonly array $definition;

    /**
     * @param array<string, mixed> $fields see WorkflowFields
     */
    public function __construct(
        public readonly array $fields,
        private readonly ShopCatalog $catalog,
        private readonly ConditionCompiler $conditions
    ) {
        $this->definition = (array) json_decode((string) $fields['definition'], true);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getSteps(): array
    {
        return array_filter((array) ($this->definition['steps'] ?? []), 'is_array');
    }

    /**
     * @return array<string, mixed> own titles, remarks and places of the steps
     */
    public function getUi(): array
    {
        return (array) ($this->definition['ui'] ?? []);
    }

    /**
     * @return array<string, mixed> settings of the trigger
     */
    public function getTriggerConfig(): array
    {
        return (array) ($this->definition['trigger_config'] ?? []);
    }

    /**
     * The workflow in the form the AI answers in
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $steps = [];
        foreach ($this->getSteps() as $key => $step) {
            $steps[$key] = $this->describeStep((string) $key, $step);
        }
        return [
            'name' => $this->fields['name'],
            'trigger' => $this->describeTrigger(),
            'conditions' => $this->describeConditions(
                $this->fields['conditions_serialized'],
                $this->fields['entity_type']
            ),
            'entry' => $this->definition['entry'] ?? null,
            'steps' => $steps,
        ];
    }

    public function isTriggerUnchanged(mixed $answer): bool
    {
        return $this->normalize($answer) === $this->normalize($this->describeTrigger());
    }

    /**
     * Conditions the AI returns the way it got them stay as they were
     */
    public function restoreConditions(mixed $answer, ?string $serialized, string $entity): ?string
    {
        return $serialized !== null && $serialized !== ''
            && $this->normalize($answer) === $this->normalize($this->describeConditions($serialized, $entity))
            ? $serialized
            : null;
    }

    /**
     * Is this the shortened text the AI got for a setting?
     */
    public function isUnchanged(string $stepKey, string $setting, mixed $answer): bool
    {
        $step = $this->getSteps()[$stepKey] ?? [];

        return isset($step['config'][$setting])
            && $this->normalize($this->describeStep($stepKey, $step)['config'][$setting] ?? null)
                === $this->normalize($answer);
    }

    /**
     * @return mixed[] what the steps have for a setting
     */
    public function getSettings(string $name): array
    {
        return array_column(array_column($this->getSteps(), 'config'), $name);
    }

    /**
     * A new text with one of the marks would replace the part the AI never saw
     */
    public static function hasMark(mixed $answer): bool
    {
        return is_string($answer)
            && (str_contains($answer, self::HIDDEN) || str_contains($answer, self::SHORTENED));
    }

    /**
     * @return array<string, mixed>
     */
    private function describeTrigger(): array
    {
        // Only trigger settings explicitly offered for drafting can leave the shop.
        $allowed = array_column($this->catalog->getTriggerForm((string) $this->fields['trigger_ref']), 'name');
        $config = array_intersect_key($this->getTriggerConfig(), array_flip($allowed));
        return [
            'type' => $this->fields['trigger_type'],
            'ref' => json_decode((string) $this->fields['trigger_ref'], true) ?? $this->fields['trigger_ref'],
            'record' => $this->fields['entity_type'],
        ] + array_filter(['config' => $config]);
    }

    /**
     * @return array<string, mixed>|string|null
     */
    private function describeConditions(?string $serialized, string $entity): array|string|null
    {
        if ($serialized === null || $serialized === '') {
            return null;
        }
        return $this->conditions->read($serialized, $entity) ?? 'conditions that only the editor can change';
    }

    /**
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private function describeStep(string $key, array $step): array
    {
        $entity = (string) $this->fields['entity_type'];
        $title = $this->getUi()['nodes'][$key]['title'] ?? null;
        if (array_key_exists('conditions_serialized', $step)) {
            $step['conditions'] = $this->describeConditions($step['conditions_serialized'], $entity);
        }
        foreach ((array) ($step['cases'] ?? []) as $index => $case) {
            $case['conditions'] = $this->describeConditions($case['conditions_serialized'] ?? null, $entity);
            unset($case['conditions_serialized']);
            $step['cases'][$index] = $case;
        }
        unset($step['conditions_serialized'], $step['revalidate_entity']);
        if (is_string($title)) {
            $step['title'] = $title;
        }
        if (($step['type'] ?? '') === Definition::STEP_ACTION) {
            $form = array_column($this->catalog->getActions()[$step['action'] ?? '']['form'] ?? [], null, 'name');
            foreach ((array) ($step['config'] ?? []) as $name => $value) {
                $step['config'][$name] = $this->describeSetting($form[$name] ?? null, (string) $name, $value);
            }
        } elseif (($step['type'] ?? '') === Definition::STEP_APPROVAL) {
            foreach ((array) ($step['config'] ?? []) as $name => $value) {
                $step['config'][$name] = match (true) {
                    $name === 'notify_emails' && str_contains((string) json_encode($value), '@') => self::HIDDEN,
                    is_string($value) => self::describeText($value),
                    default => $value,
                };
            }
        }
        return $step;
    }

    /**
     * @param array<string, mixed>|null $field
     */
    private function describeSetting(?array $field, string $name, mixed $value): mixed
    {
        // An address or a header can contain a key that somebody didn't store as one
        if ($field === null || !FieldRules::isForAi($field) || $name === 'headers') {
            return self::HIDDEN;
        }
        if (!is_string($value)) {
            return $value;
        }
        // Keep the address of a person in the shop. Variable references such as
        // {{ trigger.customer_email }} are useful context and carry no address.
        if (($field['format'] ?? '') === 'emails' && str_contains($value, '@')) {
            return self::HIDDEN;
        }
        if ($field['type'] === 'conditions') {
            return $this->describeConditions($value, (string) $field['entity']);
        }
        return self::describeText($value);
    }

    /**
     * Without names of keys, and without the parts of an address that can hold one
     */
    private static function describeText(string $value): string
    {
        $value = (string) preg_replace(
            [
                '/\{\{[^{}]*\bsecrets\.[^{}]*\}\}/',
                '~(https?://)[^\s/?#@"\'<>]*@~i',
                // An address can go on after a placeholder with spaces
                '~(https?://(?>\{\{[^{}]*\}\}|[^\s?#"\'<>])+)[?#](?>\{\{[^{}]*\}\}|[^\s"\'<>])*~i',
            ],
            [self::HIDDEN, '$1' . self::HIDDEN . '@', '$1?' . self::HIDDEN],
            $value
        );

        return mb_strlen($value) > self::SHOWN_LENGTH
            ? mb_substr($value, 0, self::SHOWN_LENGTH) . ' ' . self::SHORTENED
            : $value;
    }

    private function normalize(mixed $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return is_scalar($value) ? (string) $value : $value;
            }
            if (!array_is_list($value)) {
                ksort($value);
            }
            return array_map($sort, $value);
        };
        return (string) json_encode($sort($value));
    }
}
