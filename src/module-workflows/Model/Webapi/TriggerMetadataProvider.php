<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Webapi;

use Magento\Framework\Phrase;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * GET /V1/workflows/meta/triggers (F6, canvas stage 1): projects the merged
 * workflow_triggers.xml metadata (TriggerRegistry) to DTOs. Read-only.
 */
class TriggerMetadataProvider implements TriggerMetadataProviderInterface
{
    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly TriggerAvailability $triggerAvailability
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getTriggers(): array
    {
        $triggers = [];
        foreach ($this->triggerRegistry->getAll() as $event => $trigger) {
            $event = (string) ($trigger['event'] ?? $event);
            $triggers[] = new TriggerMetadata(
                $event,
                (string) ($trigger['entity'] ?? ''),
                (string) $this->translate($trigger['label'] ?? $event),
                $this->translate($trigger['group'] ?? null),
                $this->triggerAvailability->isAvailable($event),
                $this->translate($trigger['description'] ?? null)
            );
        }
        return $triggers;
    }

    /**
     * Labels come from workflow_triggers.xml and are collected for translation there
     */
    private function translate(?string $text): ?string
    {
        return $text === null ? null : (string) new Phrase($text);
    }
}
