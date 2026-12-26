<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Product;

use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;

/**
 * Runs actions in a workflow that works on products.
 */
abstract class ProductActionTestCase extends ActionTestCase
{
    protected function buildContext(
        int $entityId,
        int $storeId = 1,
        string $currentStep = 's1',
        string $uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        array $trigger = [],
        array $steps = [],
        array $workflow = ['id' => 1, 'name' => 'Integration Workflow', 'entity_type' => 'catalog_product']
    ): ExecutionContextInterface {
        return parent::buildContext($entityId, $storeId, $currentStep, $uuid, $trigger, $steps, $workflow);
    }
}
