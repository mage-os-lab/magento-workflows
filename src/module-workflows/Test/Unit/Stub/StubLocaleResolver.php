<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\Locale\ResolverInterface;

/**
 * The language of the signed-in person
 */
class StubLocaleResolver implements ResolverInterface
{
    public function __construct(private string $locale = 'en_US')
    {
    }

    public function getDefaultLocalePath()
    {
        return '';
    }

    public function setDefaultLocale($locale)
    {
        return $this;
    }

    public function getDefaultLocale()
    {
        return 'en_US';
    }

    public function setLocale($locale = null)
    {
        $this->locale = (string) $locale;
        return $this;
    }

    public function getLocale()
    {
        return $this->locale;
    }

    public function emulate($scopeId)
    {
        return null;
    }

    public function revert()
    {
        return null;
    }
}
