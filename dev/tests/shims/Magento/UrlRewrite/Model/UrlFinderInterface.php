<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\UrlRewrite\Model;

/**
 * Standalone-runner shim — signature-faithful.
 */
interface UrlFinderInterface
{
    public function findOneByData(array $data);

    public function findAllByData(array $data);
}
