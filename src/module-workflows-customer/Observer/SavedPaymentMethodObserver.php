<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Observer;

use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Vault\Model\PaymentToken;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes saved payment methods a customer adds, changes or removes.
 *
 * Magento marks removed ones as inactive and writes over existing ones without
 * loading them, so the stored row before the save tells what happened. Hidden
 * ones belong to an order and aren't offered to the customer. The token itself
 * stays out of the data.
 */
class SavedPaymentMethodObserver implements ObserverInterface
{
    public const EVENT_ADDED = 'customer.payment_method.added';
    public const EVENT_CHANGED = 'customer.payment_method.changed';
    public const EVENT_REMOVED = 'customer.payment_method.removed';

    /**
     * Stored rows of the payment methods being saved
     *
     * @var \WeakMap<PaymentToken, array<string, mixed>>
     */
    private \WeakMap $stored;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ResourceConnection $resourceConnection,
        private readonly CustomerRegistry $customerRegistry
    ) {
        $this->stored = new \WeakMap();
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $token = $observer->getEvent()->getData('data_object');
        if (!$token instanceof PaymentToken || !$token->getCustomerId()) {
            return;
        }
        if ($observer->getEvent()->getName() === 'vault_payment_token_save_before') {
            $this->stored[$token] = $this->getStoredRow((int) $token->getId());
            return;
        }

        $before = $this->stored[$token] ?? [];
        unset($this->stored[$token]);
        $event = $this->getEvent($before, $token);
        if ($event !== null) {
            $this->eventPublisher->publishSafely($event, fn (): array => $this->getData($token));
        }
    }

    /**
     * @param array<string, mixed> $before
     */
    private function getEvent(array $before, PaymentToken $token): ?string
    {
        $wasSaved = ($before['is_active'] ?? false) && ($before['is_visible'] ?? false);
        $isSaved = $token->getIsActive() && $token->getIsVisible();
        if ($wasSaved !== $isSaved) {
            return $isSaved ? self::EVENT_ADDED : self::EVENT_REMOVED;
        }
        foreach ($isSaved ? ['type', 'details', 'expires_at', 'gateway_token'] : [] as $field) {
            if ((string) $before[$field] !== (string) $token->getData($field)) {
                return self::EVENT_CHANGED;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getStoredRow(int $tokenId): array
    {
        if ($tokenId === 0) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        return $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('vault_payment_token'))
                ->where('entity_id = ?', $tokenId)
        ) ?: [];
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(PaymentToken $token): array
    {
        // Cards of all known payment methods use these keys
        $details = json_decode((string) $token->getTokenDetails(), true);
        return [
            'entity_id' => (int) $token->getCustomerId(),
            'payment_method_code' => (string) $token->getPaymentMethodCode(),
            'payment_method_type' => (string) $token->getType(),
            'card_type' => (string) ($details['type'] ?? ''),
            'card_last_digits' => (string) ($details['maskedCC'] ?? ''),
            'expires_at' => (string) $token->getExpiresAt(),
            'store_id' => (int) $this->customerRegistry->retrieve((int) $token->getCustomerId())->getStoreId(),
        ];
    }
}
