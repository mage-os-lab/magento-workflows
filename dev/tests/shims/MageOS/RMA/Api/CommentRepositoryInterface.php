<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Api;

use MageOS\RMA\Api\Data\CommentInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface CommentRepositoryInterface
{
    public function save(CommentInterface $comment): CommentInterface;
}
