<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api\Data;

/**
 * A custom field of an order
 *
 * @api
 */
interface OrderFieldInterface
{
    /**
     * Get the code: the name in lower case with underscores, "gift_message"
     *
     * @return string
     */
    public function getCode(): string;

    /**
     * Get the name as the team sees it
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Get the value
     *
     * @return string
     */
    public function getValue(): string;
}
