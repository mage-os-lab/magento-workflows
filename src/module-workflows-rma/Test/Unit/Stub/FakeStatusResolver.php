<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Stub;

use MageOS\RMA\Model\RMA\StatusResolver;

/**
 * The statuses MageOS_RMA installs, with the IDs 1 to 6, and an own one
 */
class FakeStatusResolver extends StatusResolver
{
    private const CODES = [
        1 => 'new_request', 'approved', 'rejected', 'received_by_admin', 'canceled_by_customer', 'resolved',
        'my_own_status',
    ];

    public function __construct()
    {
    }

    public function getCodeById(int $statusId): ?string
    {
        return self::CODES[$statusId] ?? null;
    }

    public function getIdByCode(string $code): ?int
    {
        return array_flip(self::CODES)[$code] ?? null;
    }
}
