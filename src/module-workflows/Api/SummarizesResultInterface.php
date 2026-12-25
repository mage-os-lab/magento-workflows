<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * An action implements this when a few words say more about its result than its name.
 * Lists of runs and the result of a test show them.
 *
 * @api
 */
interface SummarizesResultInterface
{
    /**
     * What the step did, for example "Put on hold" or "Email to anna@example.com: Your order"
     *
     * @param array<string, mixed> $output what the action returned, in a real run or in a test
     * @return string an empty text shows the name of the step
     */
    public function summarizeResult(array $output): string;
}
