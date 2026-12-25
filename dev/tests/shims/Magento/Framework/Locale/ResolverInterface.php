<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Locale;

/** Shim: which language somebody reads. */
interface ResolverInterface
{
    public function getDefaultLocalePath();

    public function setDefaultLocale($locale);

    public function getDefaultLocale();

    public function setLocale($locale = null);

    public function getLocale();

    public function emulate($scopeId);

    public function revert();
}
