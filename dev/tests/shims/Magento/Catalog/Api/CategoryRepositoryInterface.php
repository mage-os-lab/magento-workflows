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
interface CategoryRepositoryInterface
{
    public function save($category);

    public function get($categoryId, $storeId = null);

    public function delete($category);

    public function deleteByIdentifier($categoryId);
}
