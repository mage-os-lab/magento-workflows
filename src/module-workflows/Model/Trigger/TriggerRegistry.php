<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use MageOS\Workflows\Model\Trigger\Config\Data;

/**
 * Facade over the merged workflow_triggers.xml metadata.
 *
 * Each trigger record is:
 * ['event' => string, 'entity' => string, 'label' => string, 'description' => ?string,
 *  'group' => ?string, 'resolver' => ?string, 'document' => ?string, 'id_field' => ?string,
 *  'setting' => ?['path' => string, 'note' => ?string, 'field' => ?string,
 *                 'label' => ?string, 'summary' => ?string, 'summary_one' => ?string, 'max' => int, 'fallback' => int],
 *  'fields' => [['name' => string, 'label' => string, 'sample' => ?string], ...]]
 */
class TriggerRegistry
{
    public function __construct(
        private readonly Data $configData
    ) {
    }

    /**
     * All declared triggers, keyed by event name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAll(): array
    {
        $triggers = $this->configData->get('triggers');

        return is_array($triggers) ? $triggers : [];
    }

    /**
     * Metadata for a single async event, or null when the event is not declared.
     *
     * @return array<string, mixed>|null
     */
    public function getByEvent(string $event): ?array
    {
        return $this->getAll()[$event] ?? null;
    }

    /**
     * Label and well-known fields of an entity type, or null when none are declared.
     *
     * @return array{type: string, label: string, fields: array<int, array{name: string, label: string, sample: ?string}>}|null
     */
    public function getEntity(string $entityType): ?array
    {
        return $this->configData->get('entities')[$entityType] ?? null;
    }
}
