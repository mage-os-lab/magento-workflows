<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

/**
 * An optional starting point for the merchant to review in a local form.
 * A suggestion never becomes a trigger setting on its own.
 */
interface TriggerSuggestionInterface extends TriggerFormInterface
{
    /** Describe the accepted shape without naming any shop records. */
    public function describeSuggestion(): string;

    /**
     * Return only validated fields for the editor. Omit the suggestion if it is incomplete.
     *
     * @return array<string, mixed>|null
     */
    public function suggestion(mixed $value): ?array;
}
