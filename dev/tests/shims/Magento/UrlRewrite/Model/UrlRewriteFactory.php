<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\UrlRewrite\Model;

/**
 * Standalone-runner shim, generated in a real shop.
 */
class UrlRewriteFactory
{
    public function create(array $data = [])
    {
        return new \Magento\Framework\DataObject($data);
    }
}
