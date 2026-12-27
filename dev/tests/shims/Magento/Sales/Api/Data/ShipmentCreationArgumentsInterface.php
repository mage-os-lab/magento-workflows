<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Api\Data;

/**
 * Standalone-runner shim. The real extension attributes parameter type is a
 * generated interface.
 */
interface ShipmentCreationArgumentsInterface
{
    public function getExtensionAttributes();

    public function setExtensionAttributes(ShipmentCreationArgumentsExtensionInterface $extensionAttributes);
}
