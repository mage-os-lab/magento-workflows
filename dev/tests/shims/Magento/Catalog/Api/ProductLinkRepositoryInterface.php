<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Catalog\Api;

/**
 * Standalone-runner shim — signature-faithful, parameter types widened.
 */
interface ProductLinkRepositoryInterface
{
    public function getList($product);

    public function save($entity);

    public function delete($entity);

    public function deleteById($sku, $type, $linkedProductSku);
}
