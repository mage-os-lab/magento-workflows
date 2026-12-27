<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Adds something to what the visual editor gets from the server. Register
 * implementations into Model\Editor\EditorConfigPool.
 *
 * @api
 */
interface EditorConfigProviderInterface
{
    /**
     * Called for every page of the editor. Leave out what this person can't use.
     *
     * @return array{
     *     endpoints?: array<string, string>,
     *     grants?: array<string, bool>,
     *     limits?: array<string, int>,
     *     notices?: array<string, string>,
     *     suggestion?: array{prompt?: string, source?: string, error?: string},
     *     searchWords?: array<string, array<string, string>>,
     *     emailActions?: array<string, true>,
     *     todo?: string[]
     * } notices: sentences to show above the workflow; todo: what to look at before it is turned on
     */
    public function getConfig(): array;
}
