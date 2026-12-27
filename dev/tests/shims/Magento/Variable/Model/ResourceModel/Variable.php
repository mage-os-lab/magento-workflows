<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Variable\Model\ResourceModel;

/**
 * Standalone-runner shim.
 */
class Variable extends \Magento\Framework\Model\ResourceModel\Db\AbstractDb
{
    protected function _construct()
    {
        $this->_init('variable', 'variable_id');
    }

    public function loadByCode(\Magento\Variable\Model\Variable $object, $code)
    {
        return $this;
    }
}
