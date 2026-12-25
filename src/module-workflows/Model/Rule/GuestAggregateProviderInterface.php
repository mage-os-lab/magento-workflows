<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

/**
 * Fields of a customer that are also known for a guest, by the email address
 */
interface GuestAggregateProviderInterface extends AggregateProviderInterface
{
    /**
     * @param int $storeId store view of the order or cart
     * @return array<string, mixed> like getAggregates()
     */
    public function getGuestAggregates(string $email, int $storeId): array;
}
