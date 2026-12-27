<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Wait for a single delivery, independently of live workflow subscriptions.
 * The caller checks the current user's workflow, event and record permissions.
 */
interface EventRecorderInterface
{
    public function supports(string $entity, string $event): bool;

    /**
     * @param int[] $websites
     * @return array{id: string, seconds: int}
     */
    public function start(int $user, int $workflow, string $event, array $websites): array;

    /**
     * Return an empty array while waiting, null when the window is gone.
     * A result can only be collected once.
     *
     * @param int[] $websites
     * @return array{record: int, values: array<string, string>}|array{}|null
     */
    public function take(int $user, int $workflow, string $event, array $websites, string $id): ?array;

    public function cancel(int $user, int $workflow, string $id): void;
}
