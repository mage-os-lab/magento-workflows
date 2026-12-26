<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Blog\Model;

use MageOS\Blog\Api\Data\PostInterface;
use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Post extends AbstractModel implements PostInterface
{
    public function getPostId(): ?int
    {
        $value = $this->getData('post_id');

    return $value === null ? null : (int) $value;
    }

    public function getStatus(): int
    {
        return (int) $this->getData('status');
    }
}
