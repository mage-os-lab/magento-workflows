<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Backend\Model;

/**
 * Standalone-runner shim for Magento\Backend\Model\UrlInterface — the
 * backend-specific URL builder (works regardless of the current request area,
 * e.g. from a queue consumer). It has the methods of the framework's.
 */
interface UrlInterface extends \Magento\Framework\UrlInterface
{
}
