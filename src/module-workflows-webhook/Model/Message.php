<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

use MageOS\Workflows\Model\Secrets\SecretKeyValidator;

/**
 * A small fixed envelope. Never merge sender data into the engine context.
 */
class Message
{
    public const MAX_BYTES = 16384;

    private function __construct(
        public readonly int $workflowId,
        public readonly string $connection,
        public readonly string $storeCode,
        private readonly string $eventType,
        private readonly string $reference,
        private readonly string $status,
        private readonly string $message
    ) {
    }

    public static function read(string $body): ?self
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $envelope = json_decode($body, true, 6);
        $data = $envelope['data'] ?? null;
        if (!is_array($data)
            || !is_string($envelope['type'] ?? null)
            || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}\z/', $envelope['type'])
            || !is_int($data['workflow_id'] ?? null) || $data['workflow_id'] < 1 || $data['workflow_id'] > 4294967295
            || !is_string($data['connection'] ?? null) || strlen($data['connection']) > 128
            || !(new SecretKeyValidator())->isValid($data['connection'])
            || !is_string($data['store'] ?? null) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,63}\z/', $data['store'])
        ) {
            return null;
        }
        foreach (['reference' => 128, 'status' => 128, 'message' => 1000] as $field => $limit) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                return null;
            }
        }
        if (trim($data['reference'] ?? '') === '') {
            return null;
        }
        return new self(
            $data['workflow_id'],
            $data['connection'],
            $data['store'],
            $envelope['type'],
            $data['reference'],
            $data['status'] ?? '',
            $data['message'] ?? ''
        );
    }

    /**
     * @return array<string, int|string> only the advertised fields, the verified store and a stable event identity
     */
    public function fields(int $storeId, string $deliveryId): array
    {
        return [
            'store_id' => $storeId,
            'event_id' => 'webhook:' . $this->connection . ':' . $deliveryId,
            'delivery_id' => $deliveryId,
            'event_type' => $this->eventType,
            'reference' => $this->reference,
            'status' => $this->status,
            'message' => $this->message,
        ];
    }
}
