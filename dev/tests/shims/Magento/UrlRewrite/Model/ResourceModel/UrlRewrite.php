<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\UrlRewrite\Model\ResourceModel;

/**
 * Standalone-runner shim.
 */
class UrlRewrite extends \Magento\Framework\Model\ResourceModel\Db\AbstractDb
{
    protected function _construct()
    {
        $this->_init('url_rewrite', 'url_rewrite_id');
    }
}
