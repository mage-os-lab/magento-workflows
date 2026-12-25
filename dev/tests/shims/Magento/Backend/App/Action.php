<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Magento\Backend\App;

/**
 * Standalone-runner shim: the base admin controller. The tests instantiate a
 * subclass without its constructor and set the properties they need.
 */
abstract class Action
{
    protected $_request;

    protected $_response;

    protected $_auth;

    protected $_authorization;

    protected $_formKeyValidator;

    protected $resultFactory;

    public function getRequest()
    {
        return $this->_request;
    }

    public function getResponse()
    {
        return $this->_response;
    }

    public function _processUrlKeys()
    {
        return $this->_formKeyValidator->validate($this->_request);
    }
}
