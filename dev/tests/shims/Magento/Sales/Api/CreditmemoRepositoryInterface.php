<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Api;

/**
 * Standalone-runner shim, see README.md.
 */
interface CreditmemoRepositoryInterface
{
    public function getList($searchCriteria);

    public function get($id);

    public function create();

    public function delete($entity);

    public function save($entity);
}
