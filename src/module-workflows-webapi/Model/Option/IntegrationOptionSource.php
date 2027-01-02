<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model\Option;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsWebapi\Model\Integrations;

/**
 * Active integrations, with a warning at those that may do everything.
 */
class IntegrationOptionSource extends AbstractOptionSource
{
    public function __construct(private readonly Integrations $integrations)
    {
    }

    public function getCode(): string
    {
        return 'api_integrations';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->integrations->getActive() as $id => $name) {
            $options[] = [
                'value' => (string)$id,
                'label' => $this->integrations->hasFullAccess($id)
                    ? (string)__('%1 (access to everything)', $name)
                    : $name,
            ];
        }
        return $options;
    }
}
