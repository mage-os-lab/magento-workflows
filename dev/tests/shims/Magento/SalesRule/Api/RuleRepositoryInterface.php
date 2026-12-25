<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\SalesRule\Api;

/**
 * Standalone-runner shim, see README.md.
 */
interface RuleRepositoryInterface
{
    public function save($rule);

    public function getById($ruleId);

    public function getList($searchCriteria);

    public function deleteById($ruleId);
}
