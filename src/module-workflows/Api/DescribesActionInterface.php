<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Implemented by actions that explain themselves in the editor. AbstractAction
 * does, with an empty text, so an action only has to override getDescription().
 *
 * @api
 */
interface DescribesActionInterface
{
    /**
     * One plain sentence for merchants that says what the action does; '' = none
     */
    public function getDescription(): string;
}
