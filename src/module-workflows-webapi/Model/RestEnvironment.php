<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Framework\App\ObjectManagerFactory;

/** Build a separate container with the same filesystem paths as the consumer. */
class RestEnvironment extends ObjectManagerFactory
{
    protected $_locatorClassName = RestContainer::class;
}
