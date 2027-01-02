<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\ObjectManager\FactoryInterface;

/** The service and its workflow outcome must participate in the same transaction. */
class RestContainer extends ObjectManager
{
    /**
     * @param mixed[] $sharedInstances
     */
    public function __construct(FactoryInterface $factory, ConfigInterface $config, array &$sharedInstances = [])
    {
        $sharedInstances[ResourceConnection::class] = self::getInstance()->get(ResourceConnection::class);
        $sharedInstances[Config::class] = self::getInstance()->get(ScopeConfigInterface::class);
        parent::__construct($factory, $config, $sharedInstances);
    }
}
