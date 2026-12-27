<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Filter;

/**
 * Standalone-runner shim: lower case and dashes, without the character table.
 */
class TranslitUrl
{
    public function filter($string)
    {
        return strtolower(trim((string)preg_replace('/[^0-9a-z]+/i', '-', (string)$string), '-'));
    }
}
