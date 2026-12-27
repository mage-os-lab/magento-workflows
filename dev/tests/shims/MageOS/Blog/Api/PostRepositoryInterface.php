<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Blog\Api;

use MageOS\Blog\Api\Data\PostInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface PostRepositoryInterface
{
    public function save(PostInterface $post): PostInterface;
}
