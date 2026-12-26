<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Api\Data;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CommentInterfaceFactory
{
    public function create(array $data = [])
    {
        throw new \BadMethodCallException(__METHOD__);
    }
}
