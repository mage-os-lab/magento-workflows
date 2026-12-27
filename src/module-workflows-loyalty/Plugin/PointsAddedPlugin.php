<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Plugin;

use Magento\Customer\Api\CustomerRepositoryInterface;
use MageOS\Loyalty\Model\Points;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Notices new points. The module has no events of its own.
 *
 * Points that come back after a cancellation or refund don't count: the
 * customer had them before, and must not be rewarded for them twice.
 */
class PointsAddedPlugin
{
    private const NEW_POINTS = [Points::EARN, Points::ADJUST];

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CustomerRepositoryInterface $customerRepository
    ) {
    }

    public function afterAdd(Points $subject, bool $isAdded, int $customerId, int $points, string $type): bool
    {
        if ($isAdded && $points > 0 && in_array($type, self::NEW_POINTS, true)) {
            $this->eventPublisher->publishSafely(
                'loyalty.points_added',
                function () use ($subject, $customerId, $points): array {
                    $balance = $subject->getBalance($customerId);

                    return [
                        'entity_id' => $customerId,
                        'store_id' => (int) $this->customerRepository->getById($customerId)->getStoreId(),
                        'points_added' => $points,
                        'points_before' => $balance - $points,
                        'points_after' => $balance,
                    ];
                }
            );
        }
        return $isAdded;
    }
}
