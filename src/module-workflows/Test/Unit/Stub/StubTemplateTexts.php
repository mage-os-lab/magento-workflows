<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Template\TemplateTexts;

/**
 * A shop without translations
 */
class StubTemplateTexts extends TemplateTexts
{
    public function __construct()
    {
    }

    public function translate(array $workflow): array
    {
        return $workflow;
    }
}
