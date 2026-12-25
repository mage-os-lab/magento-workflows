<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\App\Request;

/**
 * Test shim, see dev/tests/shims/README.md
 */
class InvalidRequestException extends \RuntimeException
{
    public function __construct(private readonly mixed $replaceResult)
    {
        parent::__construct('Invalid request received');
    }

    public function getReplaceResult(): mixed
    {
        return $this->replaceResult;
    }
}
