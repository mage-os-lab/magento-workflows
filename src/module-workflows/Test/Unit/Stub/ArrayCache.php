<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\App\CacheInterface;

class ArrayCache implements CacheInterface
{
    /** @var array<string, string> */
    public array $entries = [];

    public function getFrontend()
    {
        throw new \LogicException('not used');
    }

    public function load($identifier)
    {
        return $this->entries[$identifier] ?? false;
    }

    public function save($data, $identifier, $tags = [], $lifeTime = null)
    {
        $this->entries[$identifier] = (string) $data;
        return true;
    }

    public function remove($identifier)
    {
        unset($this->entries[$identifier]);
        return true;
    }

    public function clean($tags = [])
    {
        $this->entries = [];
        return true;
    }
}
