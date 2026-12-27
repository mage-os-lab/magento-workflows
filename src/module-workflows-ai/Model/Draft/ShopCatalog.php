<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionMetadataProviderInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\EntityTypeMetadataProviderInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Model\Variable\VariableCatalog;

/**
 * Everything workflows of this shop can do, for the AI: names, descriptions
 * and settings. No orders, no customers, no names of keys. Steps this person
 * may not use are missing.
 */
class ShopCatalog
{
    /** Longer lists, such as countries, are only checked in the answer */
    private const SHOWN_OPTIONS = 15;
    private const MAX_FIELDS = 60;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $actions = null;
    /** @var array<int, array{event: string, record: string, label: string, description: string}>|null */
    private ?array $triggers = null;

    public function __construct(
        private readonly ActionMetadataProviderInterface $actionMetadata,
        private readonly TriggerMetadataProviderInterface $triggerMetadata,
        private readonly EntityTypeMetadataProviderInterface $entityTypes,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly VariableCatalog $variables,
        private readonly ConditionCatalog $conditions,
        private readonly ModuleManager $moduleManager,
        private readonly TriggerSettings $triggerSettings
    ) {
    }

    /**
     * @return array<string, array<string, mixed>> code => label, description, records, form, output
     */
    public function getActions(): array
    {
        if ($this->actions === null) {
            $this->actions = [];
            foreach ($this->actionMetadata->getActions() as $action) {
                $this->actions[$action->getCode()] = [
                    'label' => $action->getLabel(),
                    'description' => $action->getDescription(),
                    'records' => array_values($action->getApplicableEntities()),
                    'form' => (array) json_decode($action->getConfigForm(), true),
                    'output' => (array) json_decode($action->getOutputFields(), true),
                ];
            }
        }
        return $this->actions;
    }

    /**
     * @return array<int, array{event: string, record: string, label: string, description: string}>
     */
    public function getTriggers(): array
    {
        if ($this->triggers === null) {
            $this->triggers = [];
            foreach ($this->triggerMetadata->getTriggers() as $trigger) {
                if ($trigger->isAvailable()) {
                    $this->triggers[] = [
                        'event' => $trigger->getEvent(),
                        'record' => $trigger->getEntity(),
                        'label' => $trigger->getLabel(),
                        'description' => (string) $trigger->getDescription(),
                    ];
                }
            }
        }
        return $this->triggers;
    }

    /**
     * What a workflow can set for its trigger, see TriggerSettings
     *
     * @return array<int, array<string, mixed>> fields as in a config form
     */
    public function getTriggerForm(string $event): array
    {
        // A provider can suggest a duration. Account choices stay in the editor.
        if ($this->triggerSettings->getField($event) === null) {
            return [];
        }
        return $this->triggerSettings->getForm($event)['fields'] ?? [];
    }

    public function hasSchedules(): bool
    {
        return $this->moduleManager->isEnabled('MageOS_WorkflowsScheduler');
    }

    public function hasApprovals(): bool
    {
        return $this->moduleManager->isEnabled('MageOS_WorkflowsApprovals');
    }

    /**
     * @return array<string, string> code => label
     */
    public function getRecordTypes(): array
    {
        $types = [];
        foreach ($this->entityTypes->getEntityTypes() as $type) {
            $types[$type->getCode()] = $type->getLabel();
        }
        return $types;
    }

    /**
     * The catalog as text. It stays the same for the same shop and person, so
     * providers can keep it and charge less for it.
     */
    public function describe(): string
    {
        return "# Triggers (event | record type | name: what happens; values only this event has)\n"
            . implode("\n", array_map($this->describeTrigger(...), $this->getTriggers()))
            . "\n\n# Record types\n"
            . implode("\n", array_map(
                $this->describeRecordType(...),
                array_keys($this->getRecordTypes()),
                $this->getRecordTypes()
            ))
            . "\n\n# Actions (code | name: what it does; * = required before activation; -> = values for later steps)\n"
            . implode("\n", array_map(
                $this->describeAction(...),
                array_keys($this->getActions()),
                $this->getActions()
            ))
            . $this->describeOrderSearch()
            . $this->describePublishing()
            . $this->describeSuggestions();
    }

    public function canChooseWebsiteTarget(): bool
    {
        $form = $this->getActions()['product.assign_websites']['form'] ?? [];
        return in_array('target', array_column($form, 'name'), true);
    }

    private function describePublishing(): string
    {
        if (!$this->canChooseWebsiteTarget()) {
            return '';
        }
        return <<<'TEXT'


# Publishing on the shop's own websites
The destination must be one of this shop's websites. A third-party marketplace is not a website in this shop.
If the merchant requests an external marketplace and no matching connector is listed, answer {"impossible":
"Explain that a connector for that marketplace is missing."}. Never substitute a local listing, a placeholder
website or a blank HTTP request. This is a missing capability, not a missing setting.
For local websites use product.assign_websites alone, mode add or remove, website_ids
as comma-separated website IDs. Do not change status, visibility or stock unless explicitly asked.
Never replace all websites unless requested. Omit website_ids if the merchant still needs to choose.
Always specify target. Use target product for a single product or given sku. On catalog.product.variant_added
or catalog.product.variant_removed the product is the parent. For the changed variant use target variant
and omit sku. To add a product together with all its sizes or colors use target with_variants and mode add.
TEXT;
    }

    private function describeSuggestions(): string
    {
        $sections = [];
        foreach ($this->getTriggers() as $trigger) {
            $provider = $this->triggerSettings->getSuggestionProvider($trigger['event']);
            if ($provider !== null) {
                $sections[] = $provider->describeSuggestion();
            }
        }
        return $sections === [] ? '' : "\n\n" . implode("\n\n", array_unique($sections));
    }

    /**
     * The suggestion is separate from the start settings. Until the merchant chooses them,
     * a provider's description can promise behavior that the actual trigger does not have.
     *
     * @param array<string, mixed> $workflow
     */
    public function triggerSummary(array $workflow): ?string
    {
        if ($workflow['trigger_type'] !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $this->triggerSettings->getSuggestionProvider($workflow['trigger_ref']) === null
        ) {
            return null;
        }
        foreach ($this->getTriggers() as $trigger) {
            if ($trigger['event'] === $workflow['trigger_ref'] && $trigger['description'] !== '') {
                return $trigger['description'];
            }
        }
        return null;
    }

    /**
     * Choices for review are separate from the workflow. Never override a local selection.
     *
     * @param array<string, mixed> $workflow
     * @return array<string, mixed>|null
     */
    public function triggerSuggestion(array $workflow, mixed $value): ?array
    {
        if (!is_array($value) || $workflow['trigger_type'] !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || !empty(json_decode($workflow['definition'], true)['trigger_config'])
            || !in_array($workflow['trigger_ref'], array_column($this->getTriggers(), 'event'), true)
        ) {
            return null;
        }
        return $this->triggerSettings->getSuggestionProvider($workflow['trigger_ref'])?->suggestion($value);
    }

    /**
     * The order state alone cannot distinguish a partial shipment. Keep guidance
     * with the available search fields, including on shops without Sales workflows.
     */
    private function describeOrderSearch(): string
    {
        if (!isset($this->getActions()['data.find_orders'])
            || !isset($this->conditions->get('data.find_orders')['fields']['awaiting_first_shipment'])
        ) {
            return '';
        }
        return <<<'TEXT'


# Order lists
For orders still unshipped after N days, data.find_orders uses this config (example for two days):
{"conditions":{"match":"all","conditions":[{"field":"record.awaiting_first_shipment","op":"==","value":"1"},
{"field":"record.created_at","op":"<=","value":"-2 days"}]},"sort":"created_at","direction":"asc","limit":1000}
This excludes virtual, canceled, complete, closed and partially shipped orders. Only add record.is_paid == "1"
if they ask for paid orders. An order's status alone cannot tell whether it has shipped. For a table of orders
use {{ steps.<key>.items | table: "increment_id: Order, created_at: Ordered" }}. Only include customer details if asked.
TEXT;
    }

    /**
     * @param array{event: string, record: string, label: string, description: string} $trigger
     */
    private function describeTrigger(array $trigger): string
    {
        $values = [];
        foreach ($this->triggerRegistry->getByEvent($trigger['event'])['fields'] ?? [] as $field) {
            $values[] = 'trigger.' . $field['name'] . ' = ' . new Phrase($field['label']);
        }
        $settings = array_map(
            static fn (array $field): string => sprintf(
                ' Setting: %s = %s, a whole number from %d to %d. %s',
                $field['name'],
                $field['label'],
                $field['min'],
                $field['max'],
                $field['help']
            ),
            $this->getTriggerForm($trigger['event'])
        );
        return $trigger['event'] . ' | ' . $trigger['record'] . ' | ' . $trigger['label'] . ': '
            . $trigger['description'] . implode('', $settings)
            . ($values === [] ? '' : ' Values: ' . implode('; ', $values));
    }

    private function describeRecordType(string $code, string $label): string
    {
        $lines = ['## ' . $code . ' (' . $label . ')'];
        $values = [];
        foreach ($this->variables->getVariables(WorkflowInterface::TRIGGER_TYPE_MANUAL, '', $code) as $variable) {
            if ($variable['named'] && !str_starts_with($variable['path'], 'workflow.')) {
                $values[] = $variable['path'] . ' = ' . $variable['label'] . ($variable['type'] === 'list'
                    ? ' (list with ' . implode(', ', $variable['columns']) . ')'
                    : '');
            }
        }
        if ($values !== []) {
            $lines[] = 'Values: ' . implode('; ', $values);
        }
        $conditions = $this->conditions->get($code);
        if ($conditions === null) {
            return implode("\n", $lines);
        }
        if ($conditions['fields'] !== []) {
            $lines[] = 'Condition fields: ' . $this->describeFields($conditions['fields']);
        }
        foreach ($conditions['groups'] as $about => $group) {
            $lines[] = 'Conditions about "' . $about . '" (' . $group['label'] . '): '
                . $this->describeFields($group['fields'], false);
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     */
    private function describeFields(array $fields, bool $withOptions = true): string
    {
        $texts = [];
        foreach (array_slice($fields, 0, self::MAX_FIELDS, true) as $code => $field) {
            $options = $field['options'];
            $texts[] = 'record.' . $code . ' = ' . $field['label'] . match (true) {
                !$withOptions => '',
                $options !== [] && count($options) <= self::SHOWN_OPTIONS => ' (' . implode(', ', $options) . ')',
                $options !== [] => ' (choose by name)',
                default => in_array($field['input'], ['date', 'numeric'], true) ? ' (' . $field['input'] . ')' : '',
            };
        }
        return implode('; ', $texts);
    }

    /**
     * @param array<string, mixed> $action
     */
    private function describeAction(string $code, array $action): string
    {
        $text = '## ' . $code . ' | ' . $action['label'] . ': ' . $action['description'];
        if ($action['records'] !== []) {
            $text .= ' Works on: ' . implode(', ', $action['records']) . '.';
        }
        foreach ($action['form'] as $field) {
            if (!FieldRules::isForAi($field)) {
                continue;
            }
            $text .= "\n- " . $field['name'] . (empty($field['required']) ? '' : '*') . ' = ' . $field['label']
                . $this->describeField($field);
        }
        if ($action['output'] !== []) {
            $text .= "\n-> " . implode(', ', array_keys($action['output']));
        }
        return $text;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function describeField(array $field): string
    {
        $options = [];
        foreach ((array) ($field['options'] ?? []) as $option) {
            $options[] = $option['value'] . (
                (string) $option['value'] === (string) $option['label'] ? '' : ' (' . $option['label'] . ')'
            );
        }
        $text = match (true) {
            $options !== [] => ', one of: ' . implode(', ', array_slice($options, 0, self::SHOWN_OPTIONS * 2)),
            isset($field['options_search']) => ', by name',
            $field['type'] === 'conditions' => ', conditions with record.<field> out of: '
                . implode(', ', array_keys($this->conditions->get((string) $field['entity'])['fields'] ?? [])),
            $field['type'] === 'variable' => ', path of a ' . ($field['accepts'] ?? 'text') . ' value without braces',
            $field['type'] === 'list_field' => ', a field of the entries of that list',
            $field['type'] === 'duration' => ', a duration such as P2D',
            $field['type'] === 'boolean' => ', true or false',
            $field['type'] === 'tags' => ', a list of texts',
            in_array($field['type'], ['number', 'integer'], true) => ', a number',
            default => '',
        };
        $default = $field['default'] ?? '';
        if (is_scalar($default) && $default !== '' && $default !== false) {
            $text .= ', default ' . $default;
        }
        foreach ((array) ($field['depends'] ?? []) as $name => $values) {
            $text .= ', only if ' . $name . ' is ' . implode(' or ', (array) $values);
        }
        // The help of an account names its address
        return $text . (empty($field['help']) || isset($field['connection']) ? '' : '. ' . $field['help']);
    }
}
