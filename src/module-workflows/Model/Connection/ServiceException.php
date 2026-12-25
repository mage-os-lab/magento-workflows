<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * A service said no, or nothing. The message says what to do.
 */
class ServiceException extends LocalizedException
{
    /**
     * @param bool $isTemporary trying again later can help
     * @param bool $isUnclear the request was sent, but nobody knows whether it worked
     */
    public function __construct(
        Phrase $phrase,
        private readonly bool $isTemporary = false,
        private readonly bool $isUnclear = false,
        ?\Exception $cause = null
    ) {
        parent::__construct($phrase, $cause);
    }

    public function isTemporary(): bool
    {
        return $this->isTemporary;
    }

    public function isUnclear(): bool
    {
        return $this->isUnclear;
    }
}
