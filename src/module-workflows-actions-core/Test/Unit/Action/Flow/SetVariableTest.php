<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Flow;

use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsActionsCore\Action\Flow\SetVariable;
use PHPUnit\Framework\TestCase;

class SetVariableTest extends TestCase
{
    public function testKeepsTheValueUnderItsNameAndAsValue(): void
    {
        $result = (new SetVariable())->execute($this->context(), ['name' => 'note', 'value' => 'SKU 1']);

        $this->assertSame(['value' => 'SKU 1', 'note' => 'SKU 1'], $result->getOutput());
    }

    public function testATestReturnsTheValueForTheNextSteps(): void
    {
        $output = (new SetVariable())->simulate($this->context(), ['name' => 'note', 'value' => 'SKU 1'])->getOutput();

        $this->assertSame('SKU 1', $output['note']);
        $this->assertSame('SKU 1', $output['value']);
        $this->assertSame('Save "SKU 1" as "note"', $output['would']);
    }

    public function testRefusesNamesThatCantBeUsedInAVariable(): void
    {
        foreach (['', 'my note', 'größe', 'a.b'] as $name) {
            $result = (new SetVariable())->execute($this->context(), ['name' => $name, 'value' => 'x']);
            $this->assertTrue($result->isFailure());
        }
    }

    private function context(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub());
    }
}
