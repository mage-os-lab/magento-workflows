<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Model;

use MageOS\RMA\Api\Data\CommentInterface;
use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Comment extends AbstractModel implements CommentInterface
{
    public function setRmaId(int $value): self
    {
        return $this->setData('rma_id', $value);
    }

    public function setAuthorType(string $value): self
    {
        return $this->setData('author_type', $value);
    }

    public function setAuthorName(string $value): self
    {
        return $this->setData('author_name', $value);
    }

    public function setComment(string $value): self
    {
        return $this->setData('comment', $value);
    }

    public function setIsVisibleToCustomer(bool $value): self
    {
        return $this->setData('is_visible_to_customer', $value);
    }
}
