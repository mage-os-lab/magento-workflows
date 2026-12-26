<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model\Option;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsRma\Model\ReturnOptions;

/**
 * The reasons for a return, for the questions of templates
 */
class ReturnReasonSource extends AbstractOptionSource
{
    public function __construct(
        private readonly ReturnOptions $options
    ) {
    }

    public function getCode(): string
    {
        return 'return_reasons';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        return $this->options->getReasons();
    }
}
