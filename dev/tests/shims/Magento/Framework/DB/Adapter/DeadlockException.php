<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\DB\Adapter;

/**
 * Standalone-runner shim, a Zend_Db_Adapter_Exception in a real shop.
 */
class DeadlockException extends \RuntimeException
{
}
