<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use Magento\Framework\Phrase;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Every value a workflow can use in its texts and settings, with a name a
 * merchant understands. Built from the same data a run gets, so whatever is
 * listed here also resolves.
 *
 * Each entry: path ("trigger.grand_total"), label, group, type ("text" or
 * "list"), common (false = only known by its code), sample, columns (lists).
 */
class VariableCatalog
{
    private const MAX_DEPTH = 3;

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly TriggerPayload $triggerPayload
    ) {
    }

    /**
     * @param int $entityId entity whose real values are used as samples; 0 = example values
     * @return array<int, array<string, mixed>>
     */
    public function getVariables(
        string $triggerType,
        string $triggerRef,
        string $entityType,
        int $entityId = 0
    ): array {
        $payload = $this->getSamplePayload($triggerType, $triggerRef, $entityType, $entityId);
        $variables = [];

        $trigger = $this->getTrigger($triggerType, $triggerRef);
        if ($trigger !== null) {
            foreach ($trigger['fields'] ?? [] as $field) {
                $this->add($variables, $payload, $field, (string) new Phrase((string) $trigger['label']));
            }
        }
        $entity = $this->triggerRegistry->getEntity($entityType);
        $entityLabel = $entity !== null ? (string) new Phrase($entity['label']) : $entityType;
        foreach ($entity['fields'] ?? [] as $field) {
            $this->add($variables, $payload, $field, $entityLabel);
        }
        $this->addRemaining($variables, $payload, 'trigger', $entityLabel, 1);

        $workflow = (string) __('Workflow');
        $variables['workflow.name'] = $this->variable('workflow.name', (string) __('Workflow name'), $workflow, true);
        $variables['workflow.id'] = $this->variable('workflow.id', (string) __('Workflow ID'), $workflow, true);

        return array_values($variables);
    }

    /**
     * The trigger data of a run on this entity. Values that only an event can
     * know (the previous status, the invoice) are filled with examples.
     *
     * @return array<string, mixed>
     */
    public function getSamplePayload(
        string $triggerType,
        string $triggerRef,
        string $entityType,
        int $entityId
    ): array {
        $payload = $entityId > 0 ? ['entity_id' => $entityId] : [];
        foreach ($this->getTrigger($triggerType, $triggerRef)['fields'] ?? [] as $field) {
            $this->set($payload, $field['name'], $field['sample']);
        }
        if ($entityId > 0) {
            return $this->triggerPayload->complete($entityType, $entityId, $payload);
        }
        foreach ($this->triggerRegistry->getEntity($entityType)['fields'] ?? [] as $field) {
            $this->set($payload, $field['name'], $field['sample']);
        }
        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTrigger(string $triggerType, string $triggerRef): ?array
    {
        return $triggerType === WorkflowInterface::TRIGGER_TYPE_EVENT
            ? $this->triggerRegistry->getByEvent($triggerRef)
            : null;
    }

    /**
     * @param array<string, array<string, mixed>> $variables
     * @param array<string, mixed> $payload
     * @param array{name: string, label: string, sample: ?string} $field
     */
    private function add(array &$variables, array $payload, array $field, string $group): void
    {
        $path = 'trigger.' . $field['name'];
        if (isset($variables[$path])) {
            return;
        }
        $value = $payload;
        foreach (explode('.', $field['name']) as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        $variables[$path] = $this->variable($path, (string) new Phrase($field['label']), $group, true, $value);
    }

    /**
     * Everything else in the data, listed by its code.
     *
     * @param array<string, array<string, mixed>> $variables
     * @param array<int|string, mixed> $data
     */
    private function addRemaining(array &$variables, array $data, string $prefix, string $group, int $depth): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix . '.' . $key;
            // The placeholder syntax allows nothing else in a path
            if (isset($variables[$path]) || !preg_match('/^[a-zA-Z0-9_\-]+$/', (string) $key)) {
                continue;
            }
            if (is_array($value) && !array_is_list($value)) {
                if ($depth < self::MAX_DEPTH) {
                    $this->addRemaining($variables, $value, $path, $group, $depth + 1);
                }
                continue;
            }
            $label = ucfirst(str_replace(['trigger.', '.', '_'], ['', ': ', ' '], $path));
            $variables[$path] = $this->variable($path, $label, $group, false, $value);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function variable(string $path, string $label, string $group, bool $common, mixed $value = null): array
    {
        $variable = [
            'path' => $path,
            'label' => $label,
            'group' => $group,
            'common' => $common,
            'type' => is_array($value) ? 'list' : 'text',
            'sample' => is_scalar($value) ? mb_substr((string) $value, 0, 120) : null,
        ];
        if (is_array($value)) {
            $first = reset($value);
            $variable['columns'] = is_array($first)
                ? array_values(array_filter(
                    array_map('strval', array_keys($first)),
                    static fn (string $column): bool => is_scalar($first[$column] ?? null)
                ))
                : [];
        }
        return $variable;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function set(array &$data, string $path, mixed $value): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $node = &$data;
        foreach ($segments as $segment) {
            $node[$segment] ??= [];
            if (!is_array($node[$segment])) {
                return;
            }
            $node = &$node[$segment];
        }
        $node[$last] ??= $value;
    }
}
