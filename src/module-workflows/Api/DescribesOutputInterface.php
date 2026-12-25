<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Implemented by actions whose result later steps can use. The editor offers
 * each field as {{ steps.<step>.<field> }}.
 *
 * @api
 */
interface DescribesOutputInterface
{
    /**
     * @return array<string, string> field name => merchant-facing label
     */
    public function getOutputFields(): array;
}
