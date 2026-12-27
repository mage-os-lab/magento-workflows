<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Model;

use Magento\Framework\DataObject;

/**
 * Standalone-runner shim: just enough to load this repo's own models. Create
 * them with ReflectionClass::newInstanceWithoutConstructor(), which also works
 * with the real class. See dev/tests/shims/README.md
 */
abstract class AbstractModel extends DataObject
{
    /** @var string */
    protected $_eventPrefix = 'core_abstract';

    /** @var string */
    protected $_eventObject = 'object';

    protected ?bool $_isObjectNew = null;

    protected function _construct()
    {
    }

    protected function _init($resourceModel)
    {
    }

    protected $_origData = null;

    public function getOrigData($key = null)
    {
        return $key === null ? $this->_origData : ($this->_origData[$key] ?? null);
    }

    public function setOrigData($key = null, $data = null)
    {
        if ($key === null) {
            $this->_origData = $this->getData();
        } else {
            $this->_origData[$key] = $data;
        }
        return $this;
    }

    public function getStoredData()
    {
        return [];
    }

    public function isObjectNew($flag = null)
    {
        if ($flag !== null) {
            $this->_isObjectNew = $flag;
        }
        return $this->_isObjectNew ?? !$this->getId();
    }

    public function getId()
    {
        return $this->getData('entity_id');
    }
}
