<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Blog\Api\Data;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface PostInterface
{
    public function getPostId(): ?int;

    public function getStatus(): int;
}
