<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * The number behind a trigger that each workflow can choose for itself: a cart counts as abandoned
 * after 3 hours in one workflow and after a day in another. Without a choice, the shop's setting counts.
 *
 * The trigger declares it in workflow_triggers.xml, the definition has it as trigger_config.
 */
class TriggerSettings
{
    /**
     * @param TriggerFormInterface[] $forms editor settings keyed by event, for non-numeric triggers
     */
    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly array $forms = []
    ) {
    }

    public function getSuggestionProvider(string $event): ?TriggerSuggestionInterface
    {
        $form = $this->forms[$event] ?? null;
        return $form instanceof TriggerSuggestionInterface ? $form : null;
    }

    /**
     * The name of the number, both in trigger_config and in the data of the event
     */
    public function getField(string $event): ?string
    {
        return $this->triggerRegistry->getByEvent($event)['setting']['field'] ?? null;
    }

    /**
     * What the shop has set, 0 for never
     */
    public function getDefault(string $event): int
    {
        $setting = $this->triggerRegistry->getByEvent($event)['setting'] ?? [];
        $value = isset($setting['path']) ? (int) $this->scopeConfig->getValue($setting['path']) : 0;

        return $value > 0 ? $value : (int) ($setting['fallback'] ?? 0);
    }

    /**
     * @param array<string, mixed> $triggerConfig of a workflow
     * @return int 0 for never
     */
    public function getValue(string $event, array $triggerConfig): int
    {
        $own = $triggerConfig[(string) $this->getField($event)] ?? null;

        return is_numeric($own) && (int) $own > 0 ? (int) $own : $this->getDefault($event);
    }

    /**
     * Whether an event is meant for a workflow, or for the shop's setting without one
     *
     * @param array<string, mixed> $data of the event
     * @param array<string, mixed> $triggerConfig of the workflow
     */
    public function isMeantFor(string $event, array $data, array $triggerConfig = []): bool
    {
        $field = $this->getField($event);
        if ($field === null) {
            return true;
        }
        $number = isset($data[$field]) ? (int) $data[$field] : $this->getDefault($event);

        return $number === $this->getValue($event, $triggerConfig);
    }

    /**
     * What the editor asks for in the start, and how it says it on the card
     *
     * @return array{fields: array<int, array<string, mixed>>, summary?: string, summaryOne?: string, exampleOnly?: string}|null
     */
    public function getForm(string $event): ?array
    {
        if (isset($this->forms[$event])) {
            return $this->forms[$event]->getForm();
        }
        $setting = $this->triggerRegistry->getByEvent($event)['setting'] ?? null;
        if (!isset($setting['field'])) {
            return null;
        }
        $default = $this->getDefault($event);

        return [
            'fields' => [array_filter([
                'name' => $setting['field'],
                'label' => (string) __((string) $setting['label']),
                'type' => 'integer',
                'min' => 1,
                'max' => $setting['max'],
                'placeholder' => $default > 0 ? (string) $default : null,
                'help' => $default > 0
                    ? (string) __('Without a number, the setting of the shop counts: %1.', $default)
                    : (string) __('Without a number, the workflow never starts.'),
            ])],
            'summary' => (string) __((string) $setting['summary']),
            'summaryOne' => (string) __((string) ($setting['summary_one'] ?? $setting['summary'])),
        ];
    }
}
