<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * TriggerRegistry over plain arrays instead of the merged XML.
 */
class StubTriggerRegistry extends TriggerRegistry
{
    /**
     * @param array<string, array<string, mixed>> $triggers event => overrides
     * @param array<string, array<string, mixed>> $entities type => description
     */
    public function __construct(private readonly array $triggers = [], private readonly array $entities = [])
    {
    }

    public function getAll(): array
    {
        $all = [];
        foreach ($this->triggers as $event => $trigger) {
            $all[$event] = $trigger + [
                'event' => $event, 'entity' => 'sales_order', 'label' => $event, 'description' => null, 'group' => null,
                'resolver' => null, 'document' => null, 'id_field' => null, 'setting' => null, 'fields' => [],
            ];
        }
        return $all;
    }

    public function getEntity(string $entityType): ?array
    {
        return $this->entities[$entityType] ?? null;
    }
}
