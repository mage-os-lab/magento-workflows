<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Config;

/**
 * Stand-in of the standalone test runner, see dev/tests/shims/README.md
 */
interface ConverterInterface
{
    /**
     * @param \DOMDocument $source
     * @return array
     */
    public function convert($source);
}
