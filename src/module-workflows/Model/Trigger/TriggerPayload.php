<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * Turns what an event delivers into what a workflow works with.
 *
 * Events differ a lot: some deliver the whole order, some only what changed,
 * some a document that belongs to the order. Workflows always see the entity
 * they run on ({{ trigger.customer_email }}), plus whatever the event added
 * ({{ trigger.from_status }}, {{ trigger.invoice.increment_id }}).
 */
class TriggerPayload
{
    /** Never stored with a run and never offered as a variable */
    private const SENSITIVE_KEYS = [
        'password_hash', 'rp_token', 'rp_token_created_at', 'confirmation', 'protect_code',
        'cc_number_enc', 'cc_cid_enc', 'cc_debug_request_body', 'cc_debug_response_body',
        'cc_debug_response_serialized',
    ];

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly HydrationProviderInterface $hydrationProvider
    ) {
    }

    /**
     * Point the payload at the entity the workflow runs on. An invoice event
     * delivers an invoice whose entity_id is not the order's.
     *
     * @param array<string, mixed> $data event payload as delivered
     * @return array<string, mixed>
     */
    public function identify(string $event, array $data): array
    {
        $trigger = $this->triggerRegistry->getByEvent($event);
        $document = (string) ($trigger['document'] ?? '');
        if ($document === '') {
            return $data;
        }
        return array_filter([
            'entity_id' => (int) ($data[(string) ($trigger['id_field'] ?? '')] ?? 0),
            'store_id' => $data['store_id'] ?? null,
            $document => $data,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Add the entity's own data. The event's values win: they describe the
     * moment it happened.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function complete(string $entityType, int $entityId, array $payload): array
    {
        $entity = $entityId > 0 ? $this->hydrationProvider->getEntity($entityType, $entityId) : null;

        return $this->withoutSensitiveData($payload + (array) $entity?->getData());
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function withoutSensitiveData(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_object($value) || in_array($key, self::SENSITIVE_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->withoutSensitiveData($value) : $value;
        }
        return $clean;
    }
}
