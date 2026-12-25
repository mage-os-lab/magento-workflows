<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Api;

/**
 * Standalone-runner shim, see README.md.
 */
interface GroupRepositoryInterface
{
    public function save($group);

    public function getById($id);

    public function getList($searchCriteria);

    public function delete($group);

    public function deleteById($id);
}
