<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\UrlRewrite\Helper;

/**
 * Standalone-runner shim: only the slash check.
 */
class UrlRewrite
{
    public function validateRequestPath($requestPath)
    {
        if (str_contains((string)$requestPath, '//')) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Do not use two slashes.'));
        }
        return true;
    }
}
