<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;

/**
 * Builds the fields of a workflow from the AI's answer. Only known triggers,
 * steps, settings and fields get through. Everything else is a problem that
 * the AI has to correct.
 */
class DraftCompiler
{
    private const EDGES = [
        Definition::STEP_ACTION => ['next'],
        Definition::STEP_DELAY => ['next'],
        Definition::STEP_BRANCH => ['on_true', 'on_false'],
        Definition::STEP_SWITCH => ['default'],
        Definition::STEP_WAIT => ['on_event', 'on_timeout'],
        Definition::STEP_FOREACH => ['body', 'next'],
        Definition::STEP_APPROVAL => ['on_approved', 'on_rejected', 'on_timeout'],
        Definition::STEP_STOP => [],
    ];
    /** Settings of steps that aren't actions, as in a config form */
    private const SETTINGS = [
        Definition::STEP_DELAY => ['duration' => 'duration', 'at' => 'text', 'business_days' => 'boolean'],
        Definition::STEP_WAIT => ['event' => 'text', 'timeout' => 'duration'],
        Definition::STEP_APPROVAL => [
            'title' => 'text', 'instructions' => 'text', 'timeout' => 'duration', 'assignee_role' => 'text',
            'assignee_user' => 'text', 'notify_emails' => 'text', 'remind_every' => 'duration',
            'reject_needs_note' => 'boolean', 'allow_bulk' => 'boolean',
        ],
    ];
    /** Settings that name one of many => source of the names */
    private const BY_NAME = ['assignee_role' => 'approval_roles', 'assignee_user' => 'approval_people'];
    private const MAX_STEPS = 50;

    public function __construct(
        private readonly ShopCatalog $catalog,
        private readonly ConditionCompiler $conditions,
        private readonly SettingCompiler $settings,
        private readonly VariableCheck $variableCheck,
        private readonly AddressCheck $addressCheck
    ) {
    }

    /**
     * @param array<string, mixed> $answer
     * @param string $description the merchant's own words
     * @param string[] $problems what the AI has to correct
     * @param string[] $openPoints what only the merchant can do
     * @return array<string, mixed> posted fields, see WorkflowFields
     */
    public function compile(
        array $answer,
        string $description,
        ?CurrentWorkflow $current,
        array &$problems,
        array &$openPoints
    ): array {
        $trigger = $this->compileTrigger($answer['trigger'] ?? null, $current, $problems);
        $triggerConfig = $this->compileTriggerConfig($answer['trigger'] ?? null, $trigger, $current, $problems);
        $entity = $trigger['entity_type'];
        $steps = [];
        $titles = [];
        $given = is_array($answer['steps'] ?? null) ? $answer['steps'] : [];
        if ($given === []) {
            $problems[] = 'There are no "steps".';
        } elseif (count($given) > self::MAX_STEPS) {
            $problems[] = sprintf('A workflow can have %d steps at most.', self::MAX_STEPS);
            $given = array_slice($given, 0, self::MAX_STEPS, true);
        }
        foreach ($given as $key => $step) {
            $key = (string) $key;
            $found = [];
            $step = is_array($step) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $key)
                ? $this->compileStep($key, $step, $current, $entity, $found, $openPoints, $titles)
                : null;
            if ($step === null && $found === []) {
                $found[] = 'is not a step. Keys have letters, digits and "_" only, steps are objects.';
            }
            if (($step['action'] ?? '') === 'product.assign_websites'
                && $this->catalog->canChooseWebsiteTarget()
                && $step !== ($current?->getSteps()[$key] ?? null)
            ) {
                $config = (array) ($step['config'] ?? []);
                if ($current === null && empty($config['website_ids'])) {
                    // A step without a destination cannot promise a listing on a named channel.
                    unset($titles[$key]);
                }
                // compileConfig fills in defaults. Check the original answer too:
                // a missing target on a variant event would change the parent.
                $selected = $given[$key]['config']['target'] ?? $current?->getSteps()[$key]['config']['target'] ?? '';
                $variantEvent = in_array($trigger['trigger_ref'], [
                    'catalog.product.variant_added', 'catalog.product.variant_removed',
                ], true);
                $ambiguous = !$selected || !isset($config['target'])
                    || ($config['target'] === 'variant' && !empty($config['sku']));
                if ($variantEvent && $ambiguous) {
                    $found[] = 'Specify target explicitly. Use target variant without sku for the changed variant, '
                        . 'target product for the parent or an explicit SKU.';
                }
            }
            foreach ($found as $problem) {
                $problems[] = sprintf('Step "%s": %s', $key, $problem);
            }
            if ($step !== null) {
                $steps[$key] = $step;
            }
        }
        $entry = $answer['entry'] ?? null;
        if (!is_string($entry) || !isset($given[$entry])) {
            $problems[] = '"entry" has to be the key of the first step.';
        }
        $this->checkEdges($steps, array_keys($given), $problems);

        $conditions = $this->compileRootConditions($answer, $current, $entity, $problems);
        if ($current !== null && $entity !== $current->fields['entity_type']) {
            array_push($problems, ...$this->findOldConditions($conditions, $steps, $entity));
        }
        $definition = ['schema' => Definition::SCHEMA_VERSION, 'steps' => $steps ?: new \stdClass(), 'entry' => $entry];
        if ($triggerConfig !== []) {
            $definition['trigger_config'] = $triggerConfig;
        }
        $ui = $this->getUi($current, $steps, $titles);
        if ($ui !== []) {
            $definition['ui'] = $ui;
        }
        $fields = $trigger + [
            'name' => $this->compileName($answer['name'] ?? '', $current),
            'conditions_serialized' => $conditions ?? '',
            'definition' => (string) json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ] + ($current->fields ?? []);
        if ($problems === []) {
            array_push($problems, ...$this->variableCheck->findProblems($fields, $current?->fields));
        }
        // The answer and not the result: a link to a sheet has turned into an ID by now
        $parts = array_intersect_key($answer, ['name' => 1, 'trigger' => 1, 'conditions' => 1, 'steps' => 1]);
        $foreign = [
            ...$this->addressCheck->findForeign($parts, [$description, $current?->fields]),
            ...($current === null ? [] : $this->findNewRecipients($given, $description, $current)),
        ];
        foreach (array_unique($foreign) as $address) {
            $problems[] = sprintf(
                'The merchant never mentioned "%s". Don\'t invent addresses: leave the setting out and name it in '
                . '"open_points".',
                $address
            );
        }

        return $fields;
    }

    /**
     * Conditions about an order are never met for a product
     *
     * @param array<string, array<string, mixed>> $steps
     * @return string[]
     */
    private function findOldConditions(?string $conditions, array $steps, string $entity): array
    {
        $trees = ['The workflow' => [$conditions]];
        foreach ($steps as $key => $step) {
            $trees[sprintf('Step "%s"', $key)] = [
                $step['conditions_serialized'] ?? null,
                ...array_column((array) ($step['cases'] ?? []), 'conditions_serialized'),
            ];
        }
        $problems = [];
        foreach ($trees as $where => $serialized) {
            foreach (array_filter($serialized) as $tree) {
                if (!$this->conditions->fits($tree, $entity)) {
                    $problems[] = sprintf(
                        '%s: the "conditions" are about the old record type. Write new ones for "%s", or null.',
                        $where,
                        $entity
                    );
                    break;
                }
            }
        }
        return $problems;
    }

    /**
     * An address that only a text of the current workflow mentions is no place to send anything to
     *
     * @param array<array-key, mixed> $given steps of the answer
     * @return string[]
     */
    private function findNewRecipients(array $given, string $description, CurrentWorkflow $current): array
    {
        $found = [];
        foreach ($given as $key => $step) {
            if (!is_array($step)) {
                continue;
            }
            $code = $step['action'] ?? $current->getSteps()[$key]['action'] ?? '';
            $form = is_string($code) ? $this->catalog->getActions()[$code]['form'] ?? [] : [];
            $formats = array_column($form, 'format', 'name') + ['notify_emails' => 'emails'];
            foreach ((array) ($step['config'] ?? []) + $step as $name => $value) {
                if ($name === 'url' || ($formats[$name] ?? '') === 'emails') {
                    $known = [$description, $current->getSettings((string) $name)];
                    array_push($found, ...$this->addressCheck->findForeign([$value], $known));
                }
            }
        }
        return $found;
    }

    /**
     * @param string[] $problems
     * @return array{trigger_type: string, trigger_ref: string, entity_type: string}
     */
    private function compileTrigger(mixed $trigger, ?CurrentWorkflow $current, array &$problems): array
    {
        if ($current !== null
            && (!is_array($trigger) || !empty($trigger['keep']) || $current->isTriggerUnchanged($trigger))
        ) {
            return [
                'trigger_type' => (string) $current->fields['trigger_type'],
                'trigger_ref' => (string) $current->fields['trigger_ref'],
                'entity_type' => (string) $current->fields['entity_type'],
            ];
        }
        $trigger = is_array($trigger) ? $trigger : [];
        $type = $trigger['type'] ?? null;
        $record = is_string($trigger['record'] ?? null) ? $trigger['record'] : '';
        $ref = '';
        $records = array_keys($this->catalog->getRecordTypes());
        if ($type === WorkflowInterface::TRIGGER_TYPE_EVENT) {
            $ref = is_string($trigger['ref'] ?? null) ? $trigger['ref'] : '';
            $matches = array_filter(
                $this->catalog->getTriggers(),
                static fn (array $known): bool => $known['event'] === $ref
            );
            $records = array_column($matches, 'record');
            if ($records === []) {
                $problems[] = sprintf('There is no event "%s". Use one of the listed triggers.', $ref);
            } elseif (count($records) === 1) {
                $record = $records[0];
            }
        } elseif ($type === WorkflowInterface::TRIGGER_TYPE_SCHEDULE && $this->catalog->hasSchedules()) {
            $ref = $trigger['ref'] ?? '';
            $ref = is_string($ref) ? $ref : (string) json_encode($ref, JSON_UNESCAPED_SLASHES);
        } elseif ($type !== WorkflowInterface::TRIGGER_TYPE_MANUAL) {
            $problems[] = 'The "trigger" needs the "type" event' . ($this->catalog->hasSchedules() ? ', schedule' : '')
                . ' or manual.';
        }
        if ($records !== [] && !in_array($record, $records, true)) {
            $problems[] = sprintf('The "record" of this trigger has to be one of: %s.', implode(', ', $records));
        }
        return ['trigger_type' => is_string($type) ? $type : '', 'trigger_ref' => $ref, 'entity_type' => $record];
    }

    /**
     * Another trigger starts without the settings of the old one
     *
     * @param array{trigger_type: string, trigger_ref: string, entity_type: string} $trigger
     * @param string[] $problems
     * @return array<string, mixed>
     */
    private function compileTriggerConfig(
        mixed $answer,
        array $trigger,
        ?CurrentWorkflow $current,
        array &$problems
    ): array {
        $given = is_array($answer) ? $answer['config'] ?? null : null;
        if (!is_array($given)) {
            return $current?->fields['trigger_ref'] === $trigger['trigger_ref'] ? $current->getTriggerConfig() : [];
        }
        $names = array_column($this->catalog->getTriggerForm($trigger['trigger_ref']), 'name');
        foreach (array_diff(array_keys($given), $names) as $unknown) {
            $problems[] = sprintf(
                'The trigger has no setting "%s". Possible: %s.',
                $unknown,
                implode(', ', $names) ?: 'none'
            );
        }
        if ($current?->fields['trigger_ref'] === $trigger['trigger_ref']) {
            // An empty config can clear a duration. Keep local choices such as a segment or a connection.
            $given = array_diff_key($current->getTriggerConfig(), array_flip($names)) + $given;
        }
        // Whether the number is a good one is checked with the whole workflow
        return array_filter($given, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param array<string, mixed> $answer
     * @param string[] $problems
     */
    private function compileRootConditions(
        array $answer,
        ?CurrentWorkflow $current,
        string $entity,
        array &$problems
    ): ?string {
        $old = $current?->fields['conditions_serialized'];
        if ($current !== null && !array_key_exists('conditions', $answer)) {
            return $old;
        }
        $given = $answer['conditions'] ?? null;

        return $current?->restoreConditions($given, $old, (string) $current->fields['entity_type'])
            ?? $this->conditions->compile($given, $entity, $problems);
    }

    /**
     * @param array<string, mixed> $step
     * @param string[] $problems
     * @param string[] $openPoints
     * @param array<string, string> $titles
     * @return array<string, mixed>|null
     */
    private function compileStep(
        string $key,
        array $step,
        ?CurrentWorkflow $current,
        string $entity,
        array &$problems,
        array &$openPoints,
        array &$titles
    ): ?array {
        $old = $current?->getSteps()[$key] ?? null;
        if (!empty($step['keep'])) {
            if ($old === null) {
                $problems[] = '"keep" is only for steps of the current workflow.';
                return null;
            }
            return array_replace($old, array_intersect_key($step, array_flip(self::EDGES[$old['type']] ?? [])));
        }
        $type = $step['type'] ?? $old['type'] ?? null;
        if (!is_string($type) || !isset(self::EDGES[$type])
            || ($type === Definition::STEP_APPROVAL && !$this->catalog->hasApprovals())
        ) {
            $problems[] = sprintf('the type "%s" doesn\'t exist.', is_string($type) ? $type : '?');
            return null;
        }
        $isSame = $old !== null && $old['type'] === $type
            && ($type !== Definition::STEP_ACTION || ($step['action'] ?? $old['action']) === $old['action']);
        $title = is_string($step['title'] ?? null) ? mb_substr(trim(strip_tags($step['title'])), 0, 80) : '';
        // "Tell the ERP" is wrong once the step sends an email
        if ($title !== '' || !$isSame) {
            $titles[$key] = $title;
        }
        $old = $isSame ? $old : null;

        $result = ['type' => $type];
        foreach (self::EDGES[$type] as $edge) {
            $result[$edge] = array_key_exists($edge, $step) ? $step[$edge] : ($old[$edge] ?? null);
        }
        switch ($type) {
            case Definition::STEP_ACTION:
                $code = (string) ($old['action'] ?? (is_string($step['action'] ?? null) ? $step['action'] : ''));
                $action = $this->catalog->getActions()[$code] ?? null;
                if ($action === null) {
                    $problems[] = sprintf('there is no action "%s". Use one of the listed actions.', $code);
                    return null;
                }
                $result['action'] = $code;
                $form = array_column($action['form'], null, 'name');
                $result['config'] = $this->compileConfig(
                    $key,
                    $form,
                    $this->leaveOutKeys($step['config'] ?? [], $form, $current, (string) $action['label'], $openPoints),
                    $old['config'] ?? [],
                    $current,
                    $problems,
                    $openPoints
                );
                break;
            case Definition::STEP_BRANCH:
                $result['conditions_serialized'] = $this->compileConditions(
                    $step,
                    $old,
                    $current,
                    $entity,
                    $problems
                );
                break;
            case Definition::STEP_SWITCH:
                $result['cases'] = $this->compileCases($step, $old, $current, $entity, $problems);
                break;
            case Definition::STEP_FOREACH:
                $list = $step['list'] ?? $old['list'] ?? null;
                $result['list'] = is_string($list) ? trim($list, '{} ') : '';
                break;
            case Definition::STEP_STOP:
                break;
            default:
                $form = [];
                foreach (self::SETTINGS[$type] as $name => $kind) {
                    $form[$name] = ['name' => $name, 'label' => $name, 'type' => $kind];
                    if (isset(self::BY_NAME[$name])) {
                        $form[$name]['label'] = (string) __('Who decides');
                        $form[$name]['options_search'] = ['source' => self::BY_NAME[$name]];
                    }
                }
                // Shorter than "config", so the AI often writes it that way
                $given = (array) ($step['config'] ?? []) + array_intersect_key($step, $form);
                $config = $this->compileConfig(
                    $key,
                    $form,
                    $given,
                    $old['config'] ?? [],
                    $current,
                    $problems,
                    $openPoints
                );
                if (is_string(((array) $config)['notify_emails'] ?? null)) {
                    $config['notify_emails'] = array_map('trim', explode(',', $config['notify_emails']));
                }
                $result['config'] = $config;
                $events = array_column($this->catalog->getTriggers(), 'event');
                if ($type === Definition::STEP_WAIT && !in_array(((array) $config)['event'] ?? '', $events, true)) {
                    $problems[] = 'the "event" to wait for has to be one of the listed triggers.';
                }
        }
        return $result;
    }

    /**
     * Which key goes to which address is up to a person. The AI only says where one is needed.
     *
     * @param array<string, array<string, mixed>> $form fields by name
     * @param string[] $openPoints
     */
    private function leaveOutKeys(
        mixed $given,
        array $form,
        ?CurrentWorkflow $current,
        string $title,
        array &$openPoints
    ): mixed {
        foreach (is_array($given) ? $given : [] as $name => $value) {
            if (!is_string($value) || empty($form[$name]['secrets'])) {
                continue;
            }
            // What the workflow used before may stay, see VariableCheck
            $given[$name] = preg_replace_callback(
                '/\{\{-?\s*(secrets\.[\w\-]+)[^{}]*\}\}/',
                static fn (array $match): string
                    => str_contains((string) $current?->fields['definition'], $match[1]) ? $match[0] : '',
                $value
            );
            if ($given[$name] !== $value) {
                $openPoints[] = (string) __(
                    '%1 needs a password or key under %2. Only you can choose it.',
                    $title,
                    $form[$name]['label']
                );
            }
        }
        return $given;
    }

    /**
     * @param array<string, array<string, mixed>> $form fields by name
     * @param array<string, mixed> $old
     * @param string[] $problems
     * @param string[] $openPoints
     * @return array<string, mixed>|\stdClass
     */
    private function compileConfig(
        string $stepKey,
        array $form,
        mixed $given,
        array $old,
        ?CurrentWorkflow $current,
        array &$problems,
        array &$openPoints
    ): array|\stdClass {
        // A new step starts like one from the list of steps
        $config = $old !== [] ? $old : array_filter(
            array_column($form, 'default', 'name'),
            static fn (mixed $default): bool => !in_array($default, [null, '', false], true)
        );
        foreach (is_array($given) ? $given : [] as $name => $value) {
            if ($current?->isUnchanged($stepKey, (string) $name, $value)) {
                continue; // also a setting that only an earlier version of the step had
            }
            $field = $form[$name] ?? null;
            if ($field === null) {
                $problems[] = sprintf(
                    'there is no setting "%s". Possible: %s.',
                    $name,
                    implode(', ', array_keys(array_filter($form, FieldRules::isForAi(...))))
                );
                continue;
            }
            if (!FieldRules::isForAi($field)) {
                continue;
            }
            if (CurrentWorkflow::hasMark($value)) {
                $problems[] = sprintf('you only got a part of "%s". Leave it out if it stays.', $name);
                continue;
            }
            $compiled = $value === null ? null : $this->settings->compile($field, $value, $problems, $openPoints);
            if ($compiled === null) {
                unset($config[$name]);
                continue;
            }
            $config[$name] = $compiled;
        }
        return $config === [] ? new \stdClass() : $config;
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $old
     * @param string[] $problems
     */
    private function compileConditions(
        array $step,
        ?array $old,
        ?CurrentWorkflow $current,
        string $entity,
        array &$problems
    ): ?string {
        $serialized = $old['conditions_serialized'] ?? null;
        if (!array_key_exists('conditions', $step)) {
            return $serialized;
        }
        return $current?->restoreConditions($step['conditions'], $serialized, (string) $current->fields['entity_type'])
            ?? $this->conditions->compile($step['conditions'], $entity, $problems);
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $old
     * @param string[] $problems
     * @return array<int, array<string, mixed>>
     */
    private function compileCases(
        array $step,
        ?array $old,
        ?CurrentWorkflow $current,
        string $entity,
        array &$problems
    ): array {
        if (!isset($step['cases'])) {
            return $old['cases'] ?? [];
        }
        $cases = [];
        foreach (is_array($step['cases']) ? array_values($step['cases']) : [] as $index => $case) {
            $case = is_array($case) ? $case : [];
            $key = is_string($case['key'] ?? null) && preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $case['key'])
                ? $case['key']
                : 'case_' . ($index + 1);
            $oldCase = array_column($old['cases'] ?? [], null, 'key')[$key] ?? null;
            $cases[$key] = array_diff_key($oldCase ?? [], ['next' => 1]) + ['key' => $key];
            $cases[$key]['conditions_serialized'] = $this->compileConditions(
                $case,
                $oldCase,
                $current,
                $entity,
                $problems
            );
            $cases[$key]['next'] = array_key_exists('next', $case) ? $case['next'] : ($oldCase['next'] ?? null);
            if (is_string($case['label'] ?? null) && trim($case['label']) !== '') {
                $cases[$key]['label'] = mb_substr(trim(strip_tags($case['label'])), 0, 80);
            }
        }
        return array_values($cases);
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @param array<int, int|string> $keys
     * @param string[] $problems
     */
    private function checkEdges(array $steps, array $keys, array &$problems): void
    {
        $keys = array_map('strval', $keys);
        foreach ($steps as $key => $step) {
            $edges = array_intersect_key($step, array_flip(self::EDGES[$step['type']]));
            foreach ((array) ($step['cases'] ?? []) as $case) {
                $edges['next of the case ' . $case['key']] = $case['next'] ?? null;
            }
            foreach ($edges as $edge => $target) {
                if ($target !== null && (!is_string($target) || !in_array($target, $keys, true))) {
                    $problems[] = sprintf(
                        'Step "%s": "%s" leads to "%s", which doesn\'t exist. Use the key of a step, or null for the '
                        . 'end.',
                        $key,
                        $edge,
                        is_string($target) ? $target : '?'
                    );
                }
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @param array<string, string> $titles new ones, empty where the old one goes
     * @return array<string, mixed>
     */
    private function getUi(?CurrentWorkflow $current, array $steps, array $titles): array
    {
        $ui = $current?->getUi() ?? [];
        $nodes = array_intersect_key((array) ($ui['nodes'] ?? []), $steps);
        foreach ($titles as $key => $title) {
            $label = $this->catalog->getActions()[$steps[$key]['action'] ?? '']['label'] ?? '';
            if ($title === '' || $title === $label) {
                unset($nodes[$key]['title']);
            } elseif (isset($steps[$key])) {
                $nodes[$key] = array_replace((array) ($nodes[$key] ?? ['x' => 0, 'y' => 0]), ['title' => $title]);
            }
        }
        if (array_diff_key($steps, (array) ($ui['nodes'] ?? [])) !== []) {
            // New steps have no place yet, so the editor arranges all of them
            unset($ui['canvas']['arranged']);
        }
        unset($ui['nodes']);

        return array_filter($ui) + ($nodes === [] ? [] : ['nodes' => $nodes]);
    }

    private function compileName(mixed $name, ?CurrentWorkflow $current): string
    {
        $name = mb_substr(trim(strip_tags(is_string($name) ? $name : '')), 0, 120);
        $old = (string) ($current?->fields['name'] ?? '');

        return $old !== '' ? $old : $name;
    }
}
