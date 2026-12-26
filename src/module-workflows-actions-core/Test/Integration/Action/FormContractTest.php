<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action;

use MageOS\Workflows\Model\Action\ActionPool;

/**
 * What the editor relies on in the form of every installed action
 */
class FormContractTest extends ActionTestCase
{
    public function testTheEditorCanShowEveryForm(): void
    {
        $actions = $this->resolve(ActionPool::class)->getAll();
        $this->assertNotEmpty($actions);

        foreach ($actions as $code => $action) {
            $fields = $action->getConfigForm();
            $names = array_column($fields, 'name');
            foreach ($fields as $field) {
                $place = $code . ', ' . ($field['name'] ?? '?');
                $this->assertNotEmpty($field['label'] ?? '', $place);
                foreach ($field['depends'] ?? [] as $other => $values) {
                    $this->assertContains($other, $names, $place);
                    // The editor calls values.map(), a single value breaks the whole page
                    $this->assertTrue(is_array($values) && array_is_list($values), $place);
                }
            }
        }
    }
}
