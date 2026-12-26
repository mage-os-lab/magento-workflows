<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model\Option;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsWebapi\Model\Routes;

/**
 * REST routes that api.call can use.
 */
class RouteOptionSource extends AbstractOptionSource
{
    public function __construct(private readonly Routes $routes)
    {
    }

    public function getCode(): string
    {
        return 'api_routes';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        return array_map(
            static fn (string $name): array => ['value' => $name, 'label' => $name],
            array_keys($this->routes->getAll())
        );
    }
}
