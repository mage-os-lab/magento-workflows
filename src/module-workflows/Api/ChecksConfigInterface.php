<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * An action implements this when its settings can be wrong in a way that no record makes right, for
 * example an address the shop never calls. The editor shows it at the field, and the workflow can't
 * go live. For email addresses and missing records the form is enough: "format" and "record".
 *
 * @api
 */
interface ChecksConfigInterface
{
    /**
     * Without contacting anyone, and with the sentences a run would fail with
     *
     * @param array<string, mixed> $config as stored, so texts can contain placeholders
     * @return array<string, string> name of the field => what is wrong
     */
    public function findConfigProblems(array $config): array;
}
