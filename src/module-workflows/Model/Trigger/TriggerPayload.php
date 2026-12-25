<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use MageOS\Workflows\Model\Lookup\RecordAccess;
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
    /** Set when the record no longer exists and the payload is all there is */
    public const KEY_DELETED = 'is_deleted';

    /** Never stored with a run, never offered as a variable and always empty for conditions */
    public const SENSITIVE_KEYS = [
        'password_hash', 'rp_token', 'rp_token_created_at', 'confirmation', 'protect_code',
        'cc_number_enc', 'cc_cid_enc', 'cc_debug_request_body', 'cc_debug_response_body',
        'cc_debug_response_serialized',
        // Orders and carts of mage-os/module-gift-card. Whoever knows the code can spend the card.
        'giftcard_code',
    ];

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly RecordAccess $recordAccess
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
     * The data of a record that is about to be deleted. Workflows run later and
     * can't load it any more.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $entityType, int $entityId): array
    {
        $data = self::withoutSensitiveData(
            (array) $this->hydrationProvider->getEntity($entityType, $entityId, true)?->getData()
        );
        return [
            'entity_id' => $entityId,
            self::KEY_DELETED => true,
        ] + array_filter($data, static fn (mixed $value): bool => is_scalar($value) || is_array($value));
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
        $record = (array) $entity?->getData();
        if (is_array($payload['items'] ?? null) && is_array($record['items'] ?? null)) {
            $payload['items'] = $this->completeItems($payload['items'], $record['items']);
        }
        $data = self::withoutSensitiveData($payload + $record);

        // The event of a review or a wishlist only has the ID of the customer
        return $entityType === HydrationProviderInterface::TYPE_CUSTOMER || !isset($payload['customer_id'])
            ? $data
            : $data + $this->getCustomer((int) $payload['customer_id']);
    }

    /**
     * What only the event knows, like the old price or a comment: its values that the record doesn't have itself
     *
     * @param array<string, mixed> $payload as the event delivered it
     * @return string[]
     */
    public function getEventFields(string $entityType, int $entityId, array $payload): array
    {
        $record = $entityId > 0 ? $this->hydrationProvider->getEntity($entityType, $entityId) : null;

        return array_map('strval', array_keys(array_diff_key($payload, (array) $record?->getData())));
    }

    /**
     * The record as it is now, for a run that goes on after a while. What only the event knew stays.
     *
     * @param array<string, mixed> $payload what the run knew so far
     * @param string[]|null $eventFields see getEventFields(); null if nobody noted them, then nothing is dropped
     * @return array<string, mixed>
     */
    public function refresh(
        string $entityType,
        int $entityId,
        array $payload,
        ?string $event = null,
        ?array $eventFields = null
    ): array {
        $record = $entityId > 0 && empty($payload[self::KEY_DELETED])
            ? $this->hydrationProvider->getEntity($entityType, $entityId)
            : null;
        if ($record === null) {
            return $payload;
        }
        // "New quantity" of an event is something else than the quantity of the product
        $declared = $this->getDeclaredFields((string) $event);
        $now = array_diff_key(
            self::withoutSensitiveData((array) $record->getData()),
            array_flip(['entity_id', 'store_id', ...array_intersect($declared, array_keys($payload))])
        );
        if ($entityType !== HydrationProviderInterface::TYPE_CUSTOMER && isset($payload['customer_id'])) {
            $now += $this->getCustomer((int) $payload['customer_id']);
        }
        if ($eventFields !== null) {
            // A special price that has ended is gone from the record, too
            $payload = array_intersect_key($payload, array_flip([
                'entity_id',
                'store_id',
                'customer_id',
                ...$declared,
                ...$eventFields,
            ]));
        }
        return $now + $payload;
    }

    /**
     * The same for the short version of a record in a digest
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null null when the record is gone
     */
    public function refreshItem(string $entityType, array $item, ?string $event = null): ?array
    {
        $entityId = (int) ($item['entity_id'] ?? 0);
        if ($entityId <= 0 || !empty($item[self::KEY_DELETED]) || !$this->hydrationProvider->canLoad($entityType)) {
            return $item;
        }
        $record = $this->hydrationProvider->getEntity($entityType, $entityId, true);
        if ($record === null) {
            return null;
        }
        $keep = array_flip(['entity_id', 'store_id', ...$this->getDeclaredFields((string) $event)]);

        return array_intersect_key($item, $keep) + array_intersect_key(
            self::withoutSensitiveData((array) $record->getData()),
            $item
        ) + array_fill_keys(array_keys($item), null);
    }

    /**
     * @return string[] names of the values that belong to an event, "invoice" for "invoice.grand_total"
     */
    private function getDeclaredFields(string $event): array
    {
        $names = array_column($this->triggerRegistry->getByEvent($event)['fields'] ?? [], 'name');

        return array_values(array_unique(array_map(
            static fn (string $name): string => explode('.', $name)[0],
            $names
        )));
    }

    /**
     * The products as they were at that moment, with what the event doesn't say, such as their pictures
     *
     * @param array<array-key, mixed> $items
     * @param array<array-key, mixed> $known
     * @return array<array-key, mixed>
     */
    private function completeItems(array $items, array $known): array
    {
        $known = array_column($known, null, 'item_id');
        foreach ($items as $index => $item) {
            $id = is_array($item) ? $item['item_id'] ?? null : null;
            $items[$index] = is_scalar($id) && is_array($known[$id] ?? null) ? $item + $known[$id] : $item;
        }
        return $items;
    }

    /**
     * How to address a customer and where to write to
     *
     * @return array<string, mixed> nothing for guests, and for somebody who may not see customers
     */
    public function getCustomer(int $customerId): array
    {
        $type = HydrationProviderInterface::TYPE_CUSTOMER;
        if ($customerId <= 0 || !$this->recordAccess->isAllowed($type)
            || !$this->hydrationProvider->canLoad($type)
        ) {
            return [];
        }
        $customer = $this->hydrationProvider->getEntity($type, $customerId);

        return $customer === null ? [] : [
            'customer_email' => $customer->getData('email'),
            'customer_firstname' => $customer->getData('firstname'),
            'customer_lastname' => $customer->getData('lastname'),
        ];
    }

    /**
     * Whether a run lost the record it is about, while it waited or before it
     * started. The data of a trigger like "Customer Deleted" was all there is
     * from the start.
     *
     * @param array<string, mixed> $payload
     */
    public function isRecordGone(string $entityType, int $entityId, array $payload, bool $fresh = true): bool
    {
        return $entityId > 0
            && empty($payload[self::KEY_DELETED])
            && $this->hydrationProvider->canLoad($entityType)
            && $this->hydrationProvider->getEntity($entityType, $entityId, $fresh) === null;
    }

    /**
     * What of a record may be stored with a run
     *
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    public static function withoutSensitiveData(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_object($value) || in_array($key, self::SENSITIVE_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? self::withoutSensitiveData($value) : $value;
        }
        return $clean;
    }
}
