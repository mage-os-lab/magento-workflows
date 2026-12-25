<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Optional companion to ActionInterface for an action that works with a
 * service somebody has to set up first, such as Slack or an AI provider.
 *
 * @api
 */
interface NeedsSetupInterface
{
    /**
     * What is missing in this shop, the page of the admin where to do it, and the permission for that page
     *
     * @return array{text: string, path: string, resource: string}|null null when everything is ready
     */
    public function getMissingSetup(): ?array;
}
