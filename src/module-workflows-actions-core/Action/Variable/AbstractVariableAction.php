<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Variable;

use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsActionsCore\Model\CustomVariables;

/**
 * What setting and clearing a custom variable have in common.
 */
abstract class AbstractVariableAction extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    BatchCapableActionInterface
{
    public function __construct(
        protected readonly CustomVariables $variables,
        protected readonly StoreScope $storeScope
    ) {
    }

    public function getGroup(): string
    {
        return (string)__('Content');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getVariableField(): array
    {
        return [
            'name' => 'code',
            'label' => (string)__('Custom variable'),
            'type' => 'select',
            'required' => true,
            'options_search' => ['source' => 'custom_variables', 'min_chars' => 0],
            'help' => (string)__(
                'From System > Custom Variables. Pages that are already in the page cache keep the old value '
                . 'until the cache is refreshed.'
            ),
        ];
    }
}
