<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * Response shape of POST /V1/workflows/validate: the validation pipeline's
 * findings plus the plain-language rendering of the posted definition.
 *
 * @api
 */
interface DefinitionValidationResultInterface
{
    /**
     * True when no error-severity findings exist (warnings do not invalidate)
     *
     * @return bool
     */
    public function getValid(): bool;

    /**
     * @return \MageOS\Workflows\Api\Data\ValidationMessageInterface[]
     */
    public function getMessages(): array;

    /**
     * Merchant-readable summary sentence of the posted definition
     *
     * @return string
     */
    public function getPlainLanguage(): string;
}
