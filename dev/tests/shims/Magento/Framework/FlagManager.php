<?php
declare(strict_types=1);

namespace Magento\Framework;

class FlagManager
{
    public function getFlagData($code)
    {
        return null;
    }

    public function saveFlag($code, $value)
    {
        return true;
    }

    public function deleteFlag($code)
    {
        return true;
    }
}
