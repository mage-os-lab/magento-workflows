<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api;

/**
 * All tags of the shop
 *
 * @api
 */
interface TagListInterface
{
    /**
     * Get all tags by name
     *
     * @return \MageOS\Tags\Api\Data\TagInterface[]
     */
    public function getList(): array;
}
