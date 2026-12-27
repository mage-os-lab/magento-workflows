<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;

/**
 * What a workflow consists of, apart from being on or off: one flat array in
 * the names the admin forms post. Drafts and archived versions store it as is.
 */
class WorkflowFields
{
    private const MAX_NAME_LENGTH = 255;

    private const DEFAULTS = [
        'name' => '',
        'trigger_type' => WorkflowInterface::TRIGGER_TYPE_EVENT,
        'trigger_ref' => '',
        'entity_type' => '',
        'conditions_serialized' => '',
        'definition' => '',
        'fan_out_relation' => '',
        'fan_out_cap' => '',
        'loop_guard_depth' => 1,
        'website_ids' => [],
    ];

    public function __construct(
        private readonly ConditionTypeResolver $typeResolver
    ) {
    }

    /**
     * Clean up posted fields. A field that wasn't posted keeps its current
     * value, except the websites: no selection posts nothing. Drafts, archived
     * versions and files can name conditions that are called differently today.
     *
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the definition isn't a JSON object
     */
    public function normalize(array $posted, array $current = []): array
    {
        $posted += ['website_ids' => []];
        $fields = array_intersect_key($posted, self::DEFAULTS)
            + array_intersect_key($current, self::DEFAULTS)
            + self::DEFAULTS;

        $websiteIds = array_filter(array_map('intval', array_filter((array) $fields['website_ids'], 'is_numeric')));
        foreach ($fields as $name => $value) {
            $fields[$name] = is_scalar($value) ? trim((string) $value) : '';
        }
        $fields['name'] = mb_substr($fields['name'], 0, self::MAX_NAME_LENGTH);
        $fields['website_ids'] = array_values(array_unique($websiteIds));
        sort($fields['website_ids']);
        $fields['loop_guard_depth'] = max(0, (int) $fields['loop_guard_depth']);
        $fields['fan_out_cap'] = (int) $fields['fan_out_cap'] > 0 ? (int) $fields['fan_out_cap'] : '';
        if ($fields['definition'] === '') {
            $fields['definition'] = self::emptyDefinition();
        }
        if (!is_array(json_decode($fields['definition'], true))) {
            throw new \InvalidArgumentException((string) __('The steps of this workflow could not be read.'));
        }

        $fields['conditions_serialized'] = $this->typeResolver->normalizeSerialized($fields['conditions_serialized']);
        $fields['definition'] = self::upgrade($this->typeResolver->normalizeDefinition($fields['definition']));

        return array_replace(self::DEFAULTS, $fields);
    }

    /**
     * @return array<string, mixed>
     */
    public function read(WorkflowInterface $workflow): array
    {
        $fanOut = json_decode((string) $workflow->getFanOut(), true);

        return $this->normalize([
            'name' => $workflow->getName(),
            'trigger_type' => $workflow->getTriggerType(),
            'trigger_ref' => $workflow->getTriggerRef(),
            'entity_type' => $workflow->getEntityType(),
            'conditions_serialized' => (string) $workflow->getConditionsSerialized(),
            'definition' => $workflow->getDefinition(),
            'fan_out_relation' => $fanOut['relation'] ?? '',
            'fan_out_cap' => $fanOut['cap'] ?? '',
            'loop_guard_depth' => $workflow->getLoopGuardDepth(),
            'website_ids' => $workflow->getWebsiteIds(),
        ]);
    }

    /**
     * @param array<string, mixed> $fields as returned by normalize()
     * @throws \InvalidArgumentException when the definition can't run
     */
    public function write(array $fields, WorkflowInterface $workflow): void
    {
        $this->writeHeader($fields, $workflow);
        $workflow->setConditionsSerialized($fields['conditions_serialized'] ?: null);
        $workflow->setDefinition(Definition::fromJson($fields['definition'])->toJson());
        $workflow->setFanOut(self::fanOutJson($fields));
        $workflow->setLoopGuardDepth($fields['loop_guard_depth']);
        $workflow->setWebsiteIds($fields['website_ids']);
    }

    /**
     * Only what the workflow list shows.
     *
     * @param array<string, mixed> $fields
     */
    public function writeHeader(array $fields, WorkflowInterface $workflow): void
    {
        $workflow->setName($fields['name']);
        $workflow->setTriggerType($fields['trigger_type']);
        $workflow->setTriggerRef($fields['trigger_ref']);
        $workflow->setEntityType($fields['entity_type']);
    }

    /**
     * Whether both do and show the same, even if they were written by different tools
     *
     * @param array<string, mixed> $one as returned by normalize()
     * @param array<string, mixed> $other
     */
    public static function isSame(array $one, array $other): bool
    {
        return self::getFingerprint($one) === self::getFingerprint($other);
    }

    /**
     * @param array<string, mixed> $fields as returned by normalize()
     */
    public static function getFingerprint(array $fields): string
    {
        return hash('sha256', (string) json_encode(self::canonical($fields), JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function fanOutJson(array $fields): ?string
    {
        if ($fields['fan_out_relation'] === '') {
            return null;
        }
        return (string) json_encode(array_filter([
            'relation' => $fields['fan_out_relation'],
            'cap' => $fields['fan_out_cap'],
        ]), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Editors get the current schema only: a wait they add means what it means today.
     *
     * @see Definition::keepOldWaits()
     */
    private static function upgrade(string $json): string
    {
        $data = (array) json_decode($json, true);
        if (!in_array($data['schema'] ?? null, Definition::SCHEMA_VERSIONS, true)
            || $data['schema'] === Definition::SCHEMA_VERSION
        ) {
            return $json;
        }
        // Not from arrays, they would turn every empty object into a list
        $definition = json_decode($json);
        $definition->schema = Definition::SCHEMA_VERSION;
        foreach (Definition::keepOldWaits($data)['steps'] ?? [] as $key => $step) {
            if (!empty($step['config']['full_days'])) {
                $definition->steps->{$key}->config->full_days = true;
            }
        }
        return (string) json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function canonical(array $fields): array
    {
        try {
            $fields['definition'] = Definition::fromJson($fields['definition'])->toJson();
        } catch (\InvalidArgumentException) {
            // An unfinished one is compared as it is
        }
        foreach (['definition', 'conditions_serialized'] as $name) {
            $fields[$name] = json_decode((string) $fields[$name], true) ?: [];
        }
        return self::sortKeys($fields);
    }

    /**
     * Compare the settings and upstream steps of a waiting run. The display
     * name and layout may change. The trigger, filters, websites, batching,
     * loop guard and every step that supplied data must still mean the same.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function sameBeforeDelay(
        array $before,
        Definition $original,
        array $after,
        Definition $published,
        string $delay
    ): bool {
        if (!$published->hasStep($delay) || ($published->getStep($delay)['type'] ?? '') !== Definition::STEP_DELAY
            || empty($published->getStep($delay)['config']['follow_changes'])
            || $published->getEnclosingLoops($delay) !== []
        ) {
            return false;
        }
        return self::beforeDelay($before, $original, $delay) === self::beforeDelay($after, $published, $delay);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int|string, mixed>
     */
    private static function beforeDelay(array $settings, Definition $definition, string $delay): array
    {
        unset($settings['name'], $settings['definition']);
        $settings['conditions_serialized'] = json_decode((string) ($settings['conditions_serialized'] ?? ''), true);
        $settings['entry'] = $definition->getEntryKey();
        $settings['trigger_config'] = $definition->getTriggerConfig();
        $settings['steps'] = [];
        foreach ($definition->getStepsBefore($delay) as $key) {
            $step = $definition->getStep($key);
            $settings['steps'][$key] = $step;
            if ($step['type'] === Definition::STEP_FOREACH) {
                foreach ($definition->getLoopSteps($key) as $inside) {
                    $settings['steps'][$inside] = $definition->getStep($inside);
                }
            }
        }
        return self::sortKeys($settings);
    }

    /**
     * @param array<int|string, mixed> $values
     * @return array<int|string, mixed>
     */
    private static function sortKeys(array $values): array
    {
        if (!array_is_list($values)) {
            ksort($values);
        }
        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::sortKeys($value) : $value, $values);
    }

    public static function emptyDefinition(): string
    {
        return '{"schema":' . Definition::SCHEMA_VERSION . ',"steps":{},"entry":null}';
    }
}
