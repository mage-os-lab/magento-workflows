<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Import;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;

/**
 * Builds the file for WorkflowImporter (docs/04-definition-format.md) from the live
 * workflow, or from the draft of one that was never live.
 *
 * Definitions only hold the names of secrets. Never resolve them here.
 */
class WorkflowExporter
{
    public function __construct(
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowFields $fields
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when the stored definition is broken
     */
    public function export(WorkflowInterface $workflow): array
    {
        $fields = $workflow->getVersion() === 0
            ? $this->lifecycle->getEditableFields($workflow)
            : $this->fields->read($workflow);

        $envelope = [
            'format' => WorkflowImporter::FORMAT,
            'name' => $fields['name'],
            'entity_type' => $fields['entity_type'],
            'trigger_type' => $fields['trigger_type'],
            'trigger_ref' => $fields['trigger_ref'],
            'conditions_serialized' => $fields['conditions_serialized'] ?: null,
            'definition' => json_decode($fields['definition'], true),
            'loop_guard_depth' => $fields['loop_guard_depth'],
        ];
        foreach ([
            'fan_out' => WorkflowFields::fanOutJson($fields),
            'aggregation' => $workflow->getAggregation(),
        ] as $name => $json) {
            if ($json !== null && $json !== '') {
                $envelope[$name] = json_decode($json, true);
            }
        }
        return $envelope;
    }

    public function toJson(WorkflowInterface $workflow): string
    {
        $envelope = $this->export($workflow);
        // An empty object became an empty list, which spec/workflow-definition.schema.json refuses
        foreach ($envelope['definition']['steps'] ?? [] as $key => $step) {
            if (($step['config'] ?? null) === []) {
                $envelope['definition']['steps'][$key]['config'] = new \stdClass();
            }
        }
        foreach (['steps', 'ui'] as $map) {
            if (($envelope['definition'][$map] ?? null) === []) {
                $envelope['definition'][$map] = new \stdClass();
            }
        }
        return json_encode(
            $envelope,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
    }
}
