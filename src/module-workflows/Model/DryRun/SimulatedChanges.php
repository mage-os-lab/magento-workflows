<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use MageOS\Workflows\Api\ExecutionContextInterface;

/**
 * What the steps of a test would have changed. A test saves nothing, so a step
 * that builds on an earlier one asks here before it looks into the database.
 */
class SimulatedChanges
{
    /** @var \WeakMap<ExecutionContextInterface, array{step: string, before: string[], asked: bool}> */
    private \WeakMap $current;

    /** @var \WeakMap<ExecutionContextInterface, array<string, array<string, mixed>>> by name and step */
    private \WeakMap $changes;

    /** @var \WeakMap<ExecutionContextInterface, array<string, array<string, mixed>>> fields by record */
    private \WeakMap $given;

    /** @var \WeakMap<ExecutionContextInterface, array<string, string[]>> types of records a step changes, by step */
    private \WeakMap $unknown;

    /** @var \WeakMap<ExecutionContextInterface, array<string, true>> steps that said what they change */
    private \WeakMap $known;

    public function __construct()
    {
        $this->current = new \WeakMap();
        $this->changes = new \WeakMap();
        $this->given = new \WeakMap();
        $this->unknown = new \WeakMap();
        $this->known = new \WeakMap();
    }

    /**
     * The test arrives at a step.
     *
     * @param string[] $before steps that can have run before it. A test also shows paths that exclude each other.
     */
    public function enter(ExecutionContextInterface $ctx, string $stepKey, array $before): void
    {
        $this->current[$ctx] = ['step' => $stepKey, 'before' => $before, 'asked' => false];
    }

    /**
     * @param string $name of what changes, for example "tags of order 5"
     */
    public function set(ExecutionContextInterface $ctx, string $name, mixed $value): void
    {
        $changes = $this->changes[$ctx] ?? [];
        $step = $this->current[$ctx]['step'] ?? '';
        unset($changes[$name][$step]); // the newest comes last
        $changes[$name][$step] = $value;
        $this->changes[$ctx] = $changes;
    }

    /**
     * The value after the earlier steps, null when none of them would change it
     */
    public function get(ExecutionContextInterface $ctx, string $name): mixed
    {
        $current = $this->current[$ctx] ?? ['step' => '', 'before' => []];
        $this->current[$ctx] = ['asked' => true] + $current;
        $values = array_intersect_key($this->changes[$ctx][$name] ?? [], array_flip($current['before']));

        return $values === [] ? null : end($values);
    }

    /**
     * Values to test with. They stand for those of the stored record.
     *
     * @param array<string, mixed> $fields
     */
    public function startWith(ExecutionContextInterface $ctx, string $entityType, int $entityId, array $fields): void
    {
        $this->given[$ctx] = [$entityType . ' ' . $entityId => $fields];
    }

    /**
     * What conditions and later steps find in the record from now on
     *
     * @param array<string, mixed> $fields all fields the step changes, none when no condition can notice it
     */
    public function setFields(ExecutionContextInterface $ctx, string $entityType, int $entityId, array $fields): void
    {
        $this->known[$ctx] = ($this->known[$ctx] ?? []) + [$this->current[$ctx]['step'] ?? '' => true];
        if ($fields !== []) {
            $name = $entityType . ' ' . $entityId;
            $this->set($ctx, $name, $fields + (array) $this->get($ctx, $name));
        }
    }

    /**
     * @return array<string, mixed> only the fields that earlier steps would have changed or the test was given
     */
    public function getFields(ExecutionContextInterface $ctx, string $entityType, int $entityId): array
    {
        $name = $entityType . ' ' . $entityId;

        return (isset($this->changes[$ctx]) ? (array) $this->get($ctx, $name) : []) + ($this->given[$ctx][$name] ?? []);
    }

    /**
     * The current step would change such a record. What it changes is unknown, unless it said so.
     *
     * @param string[] $entityTypes
     */
    public function markChanged(ExecutionContextInterface $ctx, array $entityTypes): void
    {
        $step = $this->current[$ctx]['step'] ?? '';
        if ($entityTypes !== [] && !isset($this->known[$ctx][$step])) {
            $this->unknown[$ctx] = [$step => $entityTypes] + ($this->unknown[$ctx] ?? []);
        }
    }

    /**
     * Whether an earlier step would have changed such a record in a way the test can't show
     *
     * @param string[] $entityTypes
     */
    public function isUnknown(ExecutionContextInterface $ctx, array $entityTypes): bool
    {
        $before = array_intersect_key($this->unknown[$ctx] ?? [], array_flip($this->current[$ctx]['before'] ?? []));

        return array_intersect($entityTypes, array_merge(...array_values($before))) !== [];
    }

    /**
     * Whether the current step has taken earlier steps into account
     */
    public function wasAsked(ExecutionContextInterface $ctx): bool
    {
        return $this->current[$ctx]['asked'] ?? false;
    }
}
