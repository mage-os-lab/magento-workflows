<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

/**
 * Editor settings supplied by an event source. The source also validates the settings on save.
 */
interface TriggerFormInterface
{
    /**
     * An example-only event has no live record to pick. Its message describes the test data.
     *
     * @return array{fields: array<int, array<string, mixed>>, summary?: string, summaryOne?: string, exampleOnly?: string}
     */
    public function getForm(): array;
}
