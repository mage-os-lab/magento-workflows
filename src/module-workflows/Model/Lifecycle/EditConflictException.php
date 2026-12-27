<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Framework\Exception\LocalizedException;

/**
 * Someone else changed the workflow since it was opened.
 */
class EditConflictException extends LocalizedException
{
    public function __construct(
        private readonly string $updatedAt,
        private readonly ?string $updatedBy
    ) {
        parent::__construct(__('Someone else changed this workflow in the meantime.'));
    }

    public function getUpdatedAt(): string
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?string
    {
        return $this->updatedBy;
    }
}
