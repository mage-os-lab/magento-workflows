<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Api;

use MageOS\RMA\Api\Data\RMAInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface RMARepositoryInterface
{
    public function get(int $entityId): RMAInterface;

    public function save(RMAInterface $rma): RMAInterface;
}
