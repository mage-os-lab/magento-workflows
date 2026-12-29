<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake;

use MageOS\Workflows\Model\Rule\GuestAggregateProviderInterface;

class FakeSubscriptions implements GuestAggregateProviderInterface
{
    public array $links = ['a@example.com' => 'https://shop.test/leave?a=1&b=2'];
    public array $oneClickLinks = [];
    public array $lookups = [];

    public function getGuestAggregates(string $email, int $storeId): array
    {
        $this->lookups[] = [$email, $storeId];
        return [
            'is_newsletter_subscribed' => isset($this->links[$email]),
            'unsubscribe_url' => $this->links[$email] ?? null,
            'unsubscribe_one_click_url' => $this->oneClickLinks[$email] ?? null,
        ];
    }

    public function getAttributeMetadata(): array
    {
        return [];
    }

    public function getAggregates(int $entityId): array
    {
        throw new \LogicException('The address on the order can differ from the account.');
    }
}
